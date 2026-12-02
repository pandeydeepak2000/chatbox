<?php

namespace Tests\Feature;

use App\Console\Commands\CrawlSiteCommand;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\Property;
use App\Services\Knowledge\KnowledgeSearch;
use App\Services\Knowledge\KnowledgeService;
use App\Support\OutboundUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\ChatboxFixtures;
use Tests\TestCase;

/** "Bot pura mere site dekhe": the company's own website becomes approved knowledge, kept current every night. */
class CrawlSiteTest extends TestCase
{
    use ChatboxFixtures;
    use RefreshDatabase;

    private array $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCompanies();
        OutboundUrlGuard::$resolver = fn (string $host) => ['93.184.216.34'];

        $plans = <<<'HTML'
            <html><head><title>Hosting Plans | Ambition</title><script>var x = "secret-ish code";</script></head><body>
            <header><a href="/">Home</a> <a href="/login">Log in</a></header>
            <nav>Menu Menu Menu</nav>
            <h1>Shared Web Hosting</h1>
            <div><h3>Starter Plan</h3>
              <span class="line-through" x-text="cycle === 'yearly' ? '₹948/yr' : '₹79/mo'"></span>
              <div><span>₹</span><span x-text="cycle === 'yearly' ? '468' : '39'"></span><span x-text="cycle === 'yearly' ? '/year' : '/month'"></span></div>
              <div x-text="cycle === 'yearly' ? 'Billed ₹468 for 12 months' : 'Renews at same ₹39/mo'"></div>
              <ul><li>1 Website Hosted</li><li>5 GB NVMe SSD Storage</li><li>Free SSL Certificate</li></ul>
            </div>
            <form><input name="q"><button>Search</button></form>
            <footer>Call us +91 00000 00000</footer>
            </body></html>
            HTML;
        $this->pages = [
            'https://ambition.test/robots.txt' => "User-agent: *\nDisallow: /client/\n",
            'https://ambition.test/sitemap.xml' => '<urlset><url><loc>https://ambition.test/hosting-plans</loc></url><url><loc>https://ambition.test/client/area</loc></url>'
                . '<url><loc>https://other.test/page</loc></url><url><loc>https://ambition.test/refund</loc></url></urlset>',
            'https://ambition.test/hosting-plans' => $plans,
            'https://ambition.test/refund' => '<html><head><title>Refund Policy</title></head><body><h1>Refund Policy</h1><p>Hosting can be refunded within 7 days of purchase. Domain registrations are not refundable once registered.</p></body></html>',
        ];
        $this->fakeSite();
    }

    protected function tearDown(): void
    {
        OutboundUrlGuard::$resolver = null;
        parent::tearDown();
    }

    private function fakeSite(): void
    {
        // Reads $this->pages on every request, so a test changes the site by editing that array.
        Http::fake(function ($request) {
            $page = $this->pages[$request->url()] ?? $this->pages['*'] ?? null;
            if (is_array($page)) {
                return Http::response(...$page); // [body, status, headers]
            }

            return $page === null ? Http::response('not found', 404)
                : Http::response($page, 200, ['Content-Type' => str_ends_with($request->url(), '.xml') ? 'application/xml' : (str_ends_with($request->url(), '.txt') ? 'text/plain' : 'text/html; charset=UTF-8')]);
        });
    }

    private function crawl(): void
    {
        $this->artisan('chatbox:crawl-site', ['property' => $this->siteA->id, '--url' => 'https://ambition.test'])->assertSuccessful();
    }

    public function test_site_pages_become_approved_searchable_knowledge(): void
    {
        $this->crawl();

        $docs = KnowledgeDocument::where('property_id', $this->siteA->id)->where('source_type', 'website')->get();
        $this->assertSame(['Hosting Plans | Ambition', 'Refund Policy'], $docs->pluck('title')->sort()->values()->all(), 'robots "Disallow" and other sites are skipped');
        $this->assertTrue($docs->every(fn ($d) => $d->status === 'approved'));

        $text = KnowledgeChunk::where('document_id', $docs->firstWhere('title', 'Hosting Plans | Ambition')->id)->pluck('content')->implode("\n");
        $this->assertStringContainsString('₹39/month', $text, 'prices the page fills in with JavaScript are read');
        $this->assertStringContainsString('was ₹79/mo', $text, 'a struck-through old price is marked as old');
        $this->assertStringContainsString('Renews at same ₹39/mo — Billed ₹468 for 12 months', $text);
        $this->assertStringContainsString('• 5 GB NVMe SSD Storage', $text);
        $this->assertStringNotContainsString('secret-ish', $text);
        $this->assertStringNotContainsString('Menu Menu', $text);
        $this->assertStringNotContainsString('+91 00000', $text, 'the footer is kept only on the home page');

        $hits = KnowledgeSearch::search($this->tenantA->id, $this->siteA->id, 'refund policy for hosting', 3);
        $this->assertNotEmpty($hits);
        $this->assertStringContainsString('7 days', $hits[0]['content']);
    }

    public function test_a_second_run_skips_unchanged_pages_updates_changed_ones_and_archives_removed_ones(): void
    {
        $manual = KnowledgeService::approve(KnowledgeService::createManual($this->ownerA, $this->siteA->id, 'Office', 'Our office is in Patna.'), $this->ownerA);
        $this->crawl();
        $refund = KnowledgeDocument::where('title', 'Refund Policy')->firstOrFail();
        $versionBefore = $refund->current_version_id;

        $this->crawl();
        $this->assertSame($versionBefore, $refund->fresh()->current_version_id, 'unchanged page: nothing rewritten');

        $this->pages['https://ambition.test/refund'] = str_replace('7 days', '15 days', $this->pages['https://ambition.test/refund']);
        $this->pages['https://ambition.test/sitemap.xml'] = '<urlset><url><loc>https://ambition.test/refund</loc></url></urlset>';
        $this->crawl();

        $this->assertNotSame($versionBefore, $refund->fresh()->current_version_id);
        $this->assertStringContainsString('15 days', KnowledgeChunk::where('document_id', $refund->id)->pluck('content')->implode(' '));
        $this->assertSame('archived', KnowledgeDocument::where('title', 'Hosting Plans | Ambition')->value('status'), 'a page gone from the site is no longer an answer');
        $this->assertSame('approved', $manual->fresh()->status, 'knowledge the company wrote itself is never touched');
        $this->assertSame(2, KnowledgeDocument::where('source_type', 'website')->count(), 'no duplicate documents');
    }

    public function test_private_addresses_and_redirects_off_the_site_are_never_fetched(): void
    {
        OutboundUrlGuard::$resolver = fn (string $host) => ['10.0.0.5'];
        $this->artisan('chatbox:crawl-site', ['property' => $this->siteA->id, '--url' => 'https://ambition.test'])->assertFailed();
        $this->assertSame(0, KnowledgeDocument::where('source_type', 'website')->count());

        OutboundUrlGuard::$resolver = fn (string $host) => ['93.184.216.34'];
        $this->pages = [
            'https://ambition.test/sitemap.xml' => '<urlset><url><loc>https://ambition.test/go</loc></url></urlset>',
            'https://ambition.test/go' => ['', 302, ['Location' => 'https://evil.test/steal']],
            '*' => '<html><body><p>' . str_repeat('evil text ', 30) . '</p></body></html>',
        ];
        $this->artisan('chatbox:crawl-site', ['property' => $this->siteA->id, '--url' => 'https://ambition.test'])->assertFailed();
        Http::assertSent(fn ($request) => $request->url() === 'https://ambition.test/go');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.test'));
        $this->assertSame(0, KnowledgeDocument::where('source_type', 'website')->count());
    }

    public function test_when_the_site_is_down_the_knowledge_already_read_is_kept(): void
    {
        $this->crawl();
        $this->pages = ['*' => ['down', 503, []]];
        $this->artisan('chatbox:crawl-site', ['property' => $this->siteA->id, '--url' => 'https://ambition.test'])->assertFailed();

        $this->assertSame(2, KnowledgeDocument::where('source_type', 'website')->where('status', 'approved')->count());
    }

    public function test_page_text_keeps_the_home_page_footer_for_contact_details(): void
    {
        [$title, $text] = CrawlSiteCommand::pageText('<html><head><title>Home</title></head><body><h1>Welcome</h1><p>Fast hosting.</p><footer>Email support@ambition.test</footer></body></html>', true);
        $this->assertSame('Home', $title);
        $this->assertStringContainsString('support@ambition.test', $text);
    }
}
