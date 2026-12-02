<?php

namespace App\Console\Commands;

use App\Models\KnowledgeDocument;
use App\Models\KnowledgeVersion;
use App\Models\Property;
use App\Models\User;
use App\Services\Knowledge\KnowledgeService;
use App\Support\OutboundUrlGuard;
use App\Support\SafeText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads the company's own public website and keeps it as approved knowledge for the assistant, so answers follow
 * the live site (prices, plans, policies) without anyone copying text by hand. Plain PHP + cron: works on cPanel.
 *
 *  - pages come from the site's sitemap (or links on the home page), same host only, robots.txt "Disallow" respected;
 *  - every request goes through OutboundUrlGuard (public IPs only, IP pinned, redirects checked hop by hop);
 *  - one knowledge document per page; an unchanged page is skipped, a changed page gets a new approved version,
 *    a page that left the sitemap is archived. FAQs, uploads and manual knowledge are never touched.
 */
class CrawlSiteCommand extends Command
{
    protected $signature = 'chatbox:crawl-site
        {property? : Website (property) id; default: the SaluteHost website}
        {--url= : Start address, e.g. https://salutehost.com (default: the website\'s own address)}
        {--max-pages=60 : Most pages to read in one run}';

    protected $description = 'Read the company website (sitemap) into approved assistant knowledge; unchanged pages are skipped';

    public const SOURCE = 'website';
    private const MAX_BYTES = 3_000_000;
    private const MIN_TEXT = 80;

    private string $host = '';
    private array $disallow = [];

    public function handle(): int
    {
        $properties = $this->argument('property')
            ? Property::whereKey($this->argument('property'))->get()
            : Property::where('site_name', 'like', '%SaluteHost%')->orWhereHas('tenant', fn ($q) => $q->where('name', 'like', '%SaluteHost%'))->get();
        if ($properties->isEmpty()) {
            $this->warn('No website found to read into knowledge; nothing was changed.');

            return $this->argument('property') ? self::FAILURE : self::SUCCESS;
        }

        $failed = false;
        foreach ($properties as $property) {
            $failed = ! $this->crawl($property) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function crawl(Property $property): bool
    {
        $start = (string) ($this->option('url') ?: $property->site_url);
        $parts = parse_url($start);
        if (! $start || empty($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            $this->error("{$property->site_name}: no valid website address (use --url=https://...).");

            return false;
        }
        $this->host = self::bareHost($parts['host']);
        $base = strtolower($parts['scheme']) . '://' . $parts['host'];

        $user = User::where('tenant_id', $property->tenant_id)->whereKey($property->tenant?->owner_user_id)->first()
            ?? User::where('tenant_id', $property->tenant_id)->where('role', 'admin')->orderBy('created_at')->first()
            ?? User::where('tenant_id', $property->tenant_id)->orderBy('created_at')->first();
        if (! $user) {
            $this->error("{$property->site_name}: the company has no user to record as the approver.");

            return false;
        }

        $this->disallow = $this->robotsDisallow($base);
        $urls = $this->sitemapUrls($base . '/sitemap.xml');
        $fromSitemap = (bool) $urls;
        if (! $urls) {
            $urls = array_merge([$base . '/'], $this->linksOf($base . '/'));
        }
        // One page per path: "domain-search?tld=xyz" and its 15 siblings are the same page with another filter.
        $byPath = [];
        foreach (array_filter($urls, fn ($u) => $this->allowed($u)) as $u) {
            $key = rtrim(strtolower((string) parse_url($u, PHP_URL_PATH)), '/');
            if (! isset($byPath[$key]) || (! str_contains($u, '?') && str_contains($byPath[$key], '?'))) {
                $byPath[$key] = $u;
            }
        }
        $urls = array_slice(array_values($byPath), 0, max(1, (int) $this->option('max-pages')));
        if (! $urls) {
            $this->error("{$property->site_name}: no readable pages found at {$base}.");

            return false;
        }

        $stats = ['added' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'archived' => 0];
        foreach ($urls as $url) {
            $page = $this->fetch($url);
            [$title, $text] = $page && str_contains($page['type'], 'html') ? self::pageText($page['body'], $url === $base . '/' || rtrim($url, '/') === $base) : ['', ''];
            if (mb_strlen($text) < self::MIN_TEXT) {
                $stats['skipped']++;
                continue;
            }
            try {
                $stats[$this->store($property, $user, $url, $title, $text)]++;
            } catch (\Throwable $e) {
                $this->warn("{$url}: not saved ({$e->getMessage()})");
                $stats['skipped']++;
                if (str_contains(strtolower($e->getMessage()), 'limit')) {
                    break; // plan limit for knowledge documents reached
                }
            }
            usleep(200_000); // be gentle with the website
        }

        $read = $stats['added'] + $stats['updated'] + $stats['same'];
        if ($read === 0) {
            $this->error("{$property->site_name}: no page of {$base} could be read; existing knowledge kept as it is.");

            return false;
        }

        // A page that is no longer listed in the sitemap is no longer an approved answer. Only when the sitemap itself
        // was read: a site that is down or a missing sitemap never wipes the knowledge.
        $listed = array_flip($urls);
        foreach ($fromSitemap ? $this->websiteDocs($property) : [] as $url => $doc) {
            if (! isset($listed[$url]) && $doc->status === 'approved') {
                KnowledgeService::archive($doc);
                $stats['archived']++;
            }
        }
        Cache::forget("ai_scope_vocab_{$property->tenant_id}_{$property->id}");

        $this->info(sprintf('%s: %d pages read — %d added, %d updated, %d unchanged, %d skipped, %d archived.',
            $property->site_name, count($urls), $stats['added'], $stats['updated'], $stats['same'], $stats['skipped'], $stats['archived']));

        return true;
    }

    /** @return string added|updated|same */
    private function store(Property $property, User $user, string $url, string $title, string $text): string
    {
        $text = SafeText::message("Source: {$url}\n\n{$text}");
        $hash = hash('sha256', $text);
        $title = mb_substr($title !== '' ? $title : $url, 0, 200);
        $doc = $this->websiteDocs($property)[$url] ?? null;

        if (! $doc) {
            $doc = KnowledgeService::createManual($user, $property->id, $title, $text, self::SOURCE);
            KnowledgeVersion::where('document_id', $doc->id)->update(['original_name' => mb_substr($url, 0, 200), 'sha256' => $hash]);
            KnowledgeService::approve($doc, $user);

            return 'added';
        }

        $latest = KnowledgeVersion::where('document_id', $doc->id)->orderByDesc('version')->first();
        if ($latest && $latest->sha256 === $hash && $doc->status === 'approved') {
            return 'same';
        }
        KnowledgeVersion::create([
            'document_id' => $doc->id,
            'version' => (int) ($latest?->version) + 1,
            'original_name' => mb_substr($url, 0, 200),
            'sha256' => $hash,
            'extracted_text' => $text,
            'status' => 'ready',
            'created_by' => $user->id,
        ]);
        $doc->forceFill(['title' => $title])->save();
        KnowledgeService::approve($doc, $user);

        return 'updated';
    }

    /** @return array<string, KnowledgeDocument> page address => document */
    private function websiteDocs(Property $property): array
    {
        $docs = KnowledgeDocument::where('property_id', $property->id)->where('source_type', self::SOURCE)->where('status', '!=', 'archived')->get();
        $out = [];
        foreach ($docs as $doc) {
            $url = KnowledgeVersion::where('document_id', $doc->id)->orderByDesc('version')->value('original_name');
            if ($url) {
                $out[$url] = $doc;
            }
        }

        return $out;
    }

    /**
     * Fetch one page of the same site. Every hop is vetted by OutboundUrlGuard; redirects are followed by hand and
     * only within the site.
     *
     * @return array{url: string, type: string, body: string}|null
     */
    private function fetch(string $url): ?array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            if (! $this->sameSite($url)) {
                return null;
            }
            $check = OutboundUrlGuard::check($url);
            if (! $check['ok']) {
                $this->warn("{$url}: {$check['reason']}");

                return null;
            }
            try {
                $res = Http::timeout(20)->connectTimeout(10)
                    ->withOptions(OutboundUrlGuard::httpOptions($check))
                    ->withHeaders(['User-Agent' => 'ChatBoxSiteReader/1.0 (support knowledge)', 'Accept' => 'text/html,application/xml;q=0.9'])
                    ->get($url);
            } catch (\Throwable $e) {
                $this->warn("{$url}: " . $e->getMessage());

                return null;
            }
            if ($res->redirect() && ($loc = $res->header('Location'))) {
                $url = self::absolute($loc, $url);
                continue;
            }
            if (! $res->successful()) {
                return null;
            }

            return ['url' => $url, 'type' => strtolower($res->header('Content-Type')), 'body' => substr($res->body(), 0, self::MAX_BYTES)];
        }

        return null;
    }

    /** @return array<int, string> */
    private function sitemapUrls(string $sitemap, int $depth = 0): array
    {
        $res = $this->fetch($sitemap);
        if (! $res || ! preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $res['body'], $m)) {
            return [];
        }
        $locs = array_map(fn ($u) => html_entity_decode(trim($u), ENT_QUOTES | ENT_XML1), $m[1]);
        if (stripos($res['body'], '<sitemapindex') !== false && $depth === 0) {
            $all = [];
            foreach (array_slice($locs, 0, 10) as $child) {
                $all = array_merge($all, $this->sitemapUrls($child, 1));
            }

            return $all;
        }

        return array_values(array_filter($locs, fn ($u) => $this->sameSite($u)));
    }

    /** @return array<int, string> */
    private function linksOf(string $url): array
    {
        $page = $this->fetch($url);
        if (! $page || ! preg_match_all('#<a\s[^>]*href\s*=\s*["\']([^"\'\#]+)#i', $page['body'], $m)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($h) => self::absolute(html_entity_decode($h), $url), $m[1]), fn ($u) => $this->sameSite($u)));
    }

    /** @return array<int, string> path prefixes the site asks robots not to read */
    private function robotsDisallow(string $base): array
    {
        $res = $this->fetch($base . '/robots.txt');
        if (! $res) {
            return [];
        }
        $rules = [];
        $applies = false;
        foreach (preg_split('/\R/', $res['body']) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (preg_match('/^user-agent:\s*(.+)$/i', $line, $m)) {
                $applies = trim($m[1]) === '*';
            } elseif ($applies && preg_match('/^disallow:\s*(\S+)/i', $line, $m)) {
                $rules[] = $m[1];
            }
        }

        return $rules;
    }

    private function allowed(string $url): bool
    {
        if (! $this->sameSite($url)) {
            return false;
        }
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        if (preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|gz|mp4|mp3|css|js|xml|json|ico|woff2?)$/i', $path)) {
            return false;
        }
        foreach ($this->disallow as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private function sameSite(string $url): bool
    {
        $p = parse_url($url);

        return isset($p['host']) && in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) && self::bareHost($p['host']) === $this->host;
    }

    private static function bareHost(string $host): string
    {
        return preg_replace('/^www\./', '', strtolower($host));
    }

    private static function absolute(string $href, string $from): string
    {
        $href = trim($href);
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $p = parse_url($from);
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($href, '//')) {
            return $p['scheme'] . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $root . $href;
        }
        $dir = rtrim(preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/'), '/');

        return $root . $dir . '/' . $href;
    }

    /** Cloudflare e-mail obfuscation: first byte is the key, each following byte XOR key. */
    private static function cfDecode(string $hex): ?string
    {
        if (! preg_match('/^(?:[0-9a-f]{2}){2,}$/i', $hex)) {
            return null;
        }
        $key = hexdec(substr($hex, 0, 2));
        $out = '';
        for ($i = 2; $i < strlen($hex); $i += 2) {
            $out .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
        }

        return filter_var($out, FILTER_VALIDATE_EMAIL) ? $out : null;
    }

    /**
     * Readable text of an HTML page: headings start a new paragraph, menus/scripts/forms are dropped.
     * The footer (contact details, address) is kept for the home page only, so it is not repeated on every page.
     *
     * @return array{0: string, 1: string} [title, text]
     */
    public static function pageText(string $html, bool $keepFooter = false): array
    {
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $title = trim((string) ($dom->getElementsByTagName('title')->item(0)?->textContent ?? ''));
        $title = trim(preg_replace('/\s+/u', ' ', $title));

        // Prices and labels the page fills in with JavaScript (Alpine `x-text="cycle === 'yearly' ? '468' : '39'"`) are
        // empty in the HTML: take the text from the attribute. Inline: the default (else) value; a block line: both.
        $xp = new \DOMXPath($dom);
        foreach (iterator_to_array($xp->query('//*[@x-text]')) as $el) {
            if (trim($el->textContent) !== '') {
                continue;
            }
            $expr = trim($el->getAttribute('x-text'));
            if (preg_match("/^.*?\\?\\s*'([^']*)'\\s*:\\s*'([^']*)'\\s*$/u", $expr, $m)) {
                $block = in_array(strtolower($el->tagName), ['div', 'p', 'li'], true);
                $el->textContent = $block && $m[1] !== $m[2] ? $m[2] . ' — ' . $m[1] : $m[2];
            } elseif (preg_match("/^'([^']*)'$/u", $expr, $m)) {
                $el->textContent = $m[1];
            }
        }
        // Cloudflare hides e-mail addresses from robots ("[email protected]"); the real address is XOR-encoded in the page.
        foreach (iterator_to_array($xp->query('//*[@data-cfemail] | //a[contains(@href, "/cdn-cgi/l/email-protection#")]')) as $el) {
            $hex = $el->getAttribute('data-cfemail') ?: substr(strrchr($el->getAttribute('href'), '#') ?: '', 1);
            if (($email = self::cfDecode($hex)) !== null) {
                $el->textContent = $email;
            }
        }
        // WhatsApp / phone links often show only "Chat on WhatsApp →": keep the number itself.
        foreach (iterator_to_array($xp->query('//a[contains(@href, "wa.me/") or contains(@href, "api.whatsapp.com") or starts-with(@href, "tel:")]')) as $el) {
            if (preg_match('/(?:wa\.me\/|phone=|tel:)\+?(\d{10,15})/', $el->getAttribute('href'), $m) && ! str_contains(preg_replace('/\D/', '', $el->textContent), substr($m[1], -10))) {
                $el->appendChild($dom->createTextNode(' (+' . $m[1] . ')'));
            }
        }

        // A struck-through old price is not the price: say so, or the assistant could quote it.
        foreach (iterator_to_array($xp->query('//*[contains(@class, "line-through")] | //del | //s')) as $el) {
            if (($t = trim($el->textContent)) !== '') {
                $el->textContent = 'was ' . $t;
            }
        }

        $drop = ['script', 'style', 'noscript', 'svg', 'iframe', 'template', 'nav', 'header', 'form', 'button', 'select', 'head'];
        if (! $keepFooter) {
            $drop[] = 'footer';
        }
        foreach ($drop as $tag) {
            $nodes = iterator_to_array($dom->getElementsByTagName($tag));
            foreach ($nodes as $n) {
                $n->parentNode?->removeChild($n);
            }
        }

        $out = '';
        $walk = function (\DOMNode $node) use (&$walk, &$out) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMText) {
                    $out .= preg_replace('/\s+/u', ' ', $child->wholeText); // source line breaks are not text breaks
                    continue;
                }
                if (! $child instanceof \DOMElement) {
                    continue;
                }
                $tag = strtolower($child->tagName);
                $heading = (bool) preg_match('/^h[1-6]$/', $tag);
                $block = $heading || in_array($tag, ['p', 'div', 'section', 'article', 'li', 'ul', 'ol', 'tr', 'table', 'br', 'dt', 'dd', 'header', 'footer', 'main', 'aside', 'blockquote'], true);
                if ($heading) {
                    $out .= "\n\x01"; // a heading starts a new paragraph (marker, made a blank line below)
                } elseif ($block) {
                    $out .= "\n";
                } elseif (in_array($tag, ['td', 'th'], true)) {
                    $out .= ' | ';
                }
                if ($tag === 'li') {
                    $out .= '• ';
                }
                $walk($child);
                $out .= $heading ? "\n" : ($block ? "\n" : '');
            }
        };
        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body) {
            $walk($body);
        }

        // One line per block, a blank line only before a heading (so chunks follow the page's sections).
        $lines = [];
        $last = null;
        foreach (preg_split('/\n/u', $out) as $line) {
            $para = str_contains($line, "\x01");
            $line = trim(preg_replace('/[ \t\x{00A0}\x01]+/u', ' ', $line), " |\t");
            // Mobile + desktop copies of the same text side by side: "Review within Review within 2-3 days".
            $line = preg_replace('/(?<!\w)(\S.{5,}?)\s?\1(?!\w)/u', '$1', $line);
            if ($para && $lines && end($lines) !== '') {
                $lines[] = '';
            }
            if ($line === '' || $line === '•' || $line === $last) {
                continue;
            }
            $lines[] = $line;
            $last = $line;
        }
        $text = trim(implode("\n", $lines));

        return [$title, $text];
    }
}
