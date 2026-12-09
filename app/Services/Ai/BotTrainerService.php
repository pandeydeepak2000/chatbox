<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\Faq;
use App\Models\KnowledgeDocument;
use App\Models\Property;
use Illuminate\Support\Facades\Cache;

/**
 * Configures a dedicated, website-scoped Support Assistant for any company/website
 * from its active FAQs and approved Knowledge Base without touching API keys or other companies.
 */
class BotTrainerService
{
    public static function trainProperty(Property $property, bool $forceInstructions = false): array
    {
        $property->loadMissing('tenant');
        $tenant = $property->tenant;
        $brand = SupportBot::brand($property);
        $siteUrl = trim((string) $property->site_url);

        $faqs = Faq::where('property_id', $property->id)
            ->where('is_active', true)
            ->orderBy('order')
            ->orderBy('id')
            ->get(['id', 'category', 'question']);

        $kbTitles = KnowledgeDocument::where('tenant_id', $property->tenant_id)
            ->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('property_id')->orWhere('property_id', $property->id))
            ->orderBy('title')
            ->limit(100)
            ->pluck('title');

        $scope = self::buildServiceScope($brand, $faqs, $kbTitles);
        $instructions = self::buildInstructions($brand, $siteUrl);

        $ai = AiSetting::forTenant($property->tenant_id);
        $aiUpdates = [];
        if ($forceInstructions || trim((string) $ai->service_scope) === '') {
            $aiUpdates['service_scope'] = $scope;
        }
        if ($forceInstructions || trim((string) $ai->instructions) === '') {
            $aiUpdates['instructions'] = $instructions;
        }
        if ($aiUpdates !== []) {
            $ai->forceFill($aiUpdates)->save();
        }

        $naturalAi = false;
        if ($tenant) {
            $settings = $tenant->settings ?? [];
            if (! array_key_exists('natural_ai_replies', $settings)) {
                $settings['natural_ai_replies'] = true;
                $tenant->forceFill(['settings' => $settings])->save();
            }
            $naturalAi = (bool) ($tenant->settings['natural_ai_replies'] ?? false);
        }

        Cache::forget("prop_faqs_all_{$property->id}");
        Cache::forget("ai_scope_vocab_{$property->tenant_id}_{$property->id}");

        return [
            'property_id' => $property->id,
            'brand' => $brand,
            'site_url' => $siteUrl,
            'faqs_count' => $faqs->count(),
            'knowledge_docs_count' => $kbTitles->count(),
            'natural_ai_replies' => $naturalAi,
            'ai_enabled' => (bool) $ai->enabled,
            'provider' => $ai->provider,
            'model' => $ai->model,
        ];
    }

    private static function buildServiceScope(string $brand, $faqs, $kbTitles): string
    {
        $lines = [];
        $seen = [];

        $add = function (string $item) use (&$lines, &$seen): void {
            $clean = trim(preg_replace('/\s+/', ' ', $item) ?? '');
            if ($clean === '') {
                return;
            }
            $key = mb_strtolower($clean);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $lines[] = mb_substr($clean, 0, 180);
        };

        foreach ($faqs->pluck('category')->filter() as $cat) {
            $add((string) $cat);
        }
        foreach ($kbTitles as $title) {
            $add((string) $title);
        }
        foreach ($faqs->pluck('question') as $q) {
            $add((string) $q);
        }

        if ($lines === []) {
            $lines[] = "{$brand} products, plans, billing, and customer support";
        }

        $out = '';
        foreach ($lines as $line) {
            $next = $out === '' ? $line : ($out . "\n" . $line);
            if (mb_strlen($next) > 3500) {
                break;
            }
            $out = $next;
        }

        return $out;
    }

    private static function buildInstructions(string $brand, string $siteUrl): string
    {
        $siteRef = $siteUrl !== '' ? "{$brand} ({$siteUrl})" : $brand;

        return implode("\n", [
            "You are {$brand}'s dedicated Support & Sales Assistant for {$siteRef}.",
            "- Strict website-only rule: Answer ONLY using {$brand}'s approved FAQs and website knowledge. Never share information, prices, plans, or general trivia outside {$brand}'s website and services.",
            "- Company-owned identity: You belong exclusively to {$brand} and were created by {$brand} for {$brand}'s customers. NEVER say you are a bot, AI, automated assistant, chatbot, or third-party model. Always give the same consistent answer naming {$brand} if asked who created or runs you.",
            '- Natural, concise support style: Sound like a warm, helpful support executive from the team. Give direct, tailored answers using full FAQ memory instead of dumping a long FAQ verbatim.',
            '- Language mirroring: Always match the customer\'s exact language and script (English, Hindi Devanagari, Roman Hinglish, or any requested language) and switch immediately when asked.',
            '- Safe escalation: Never claim to perform account changes, refunds, renewals, DNS edits, payment verification, or credential resets yourself — pass those cleanly to our senior support team.',
        ]);
    }
}
