<?php

namespace App\Console\Commands;

use App\Models\AiSetting;
use App\Models\Faq;
use App\Models\KnowledgeDocument;
use App\Models\Property;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SetupSaluteHostBotCommand extends Command
{
    protected $signature = 'salutehost:setup-bot
        {--crawl : Also crawl https://salutehost.com into approved knowledge}
        {--force-instructions : Overwrite existing custom instructions and service scope}';

    protected $description = 'Configure SaluteHost FAQs, service scope, and AI Support Agent instructions without touching API keys or other companies';

    public function handle(): int
    {
        $properties = $this->findSaluteHostProperties();

        if ($properties->isNotEmpty()) {
            $this->call('salutehost:sync-faqs', ['--faqs-only' => true]);
        } else {
            $this->call('salutehost:sync-faqs');
            $properties = $this->findSaluteHostProperties();
        }

        if ($properties->isEmpty()) {
            $this->error('No SaluteHost website could be found or created.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force-instructions');
        $seenTenants = [];

        foreach ($properties as $property) {
            if ($property->tenant_id && ! isset($seenTenants[$property->tenant_id])) {
                $seenTenants[$property->tenant_id] = true;
                $ai = AiSetting::forTenant($property->tenant_id);

                $updates = [];
                if ($force || trim((string) $ai->service_scope) === '') {
                    $updates['service_scope'] = $this->defaultServiceScope();
                }
                if ($force || trim((string) $ai->instructions) === '') {
                    $updates['instructions'] = $this->defaultInstructions();
                }

                if ($updates !== []) {
                    $ai->forceFill($updates)->save();
                }

                $tenant = $property->tenant;
                if ($tenant) {
                    $tSettings = $tenant->settings ?? [];
                    if (! array_key_exists('natural_ai_replies', $tSettings)) {
                        $tSettings['natural_ai_replies'] = true;
                        $tenant->forceFill(['settings' => $tSettings])->save();
                    }
                }
            }

            Cache::forget("ai_scope_vocab_{$property->tenant_id}_{$property->id}");
            Cache::forget("prop_faqs_all_{$property->id}");
        }

        if ($this->option('crawl')) {
            $this->call('chatbox:crawl-site', ['--url' => 'https://salutehost.com']);
        }

        $this->newLine();
        foreach ($properties->fresh(['tenant']) as $property) {
            $faqCount = Faq::where('property_id', $property->id)->where('is_active', true)->count();
            $kbCount = KnowledgeDocument::where('tenant_id', $property->tenant_id)
                ->where('status', 'approved')
                ->where(fn ($q) => $q->whereNull('property_id')->orWhere('property_id', $property->id))
                ->count();
            $ai = AiSetting::forTenant($property->tenant_id);
            $hasKey = trim((string) $ai->api_key) !== '';
            $aiState = ($ai->enabled && $hasKey) ? "ON ({$ai->provider} / {$ai->model})" : ($hasKey ? "OFF (key saved: {$ai->provider})" : 'OFF (no API key configured yet)');

            $this->info("SaluteHost Bot Status — {$property->site_name}");
            $this->line("  Active FAQs: {$faqCount}");
            $this->line("  Approved Knowledge Docs: {$kbCount}");
            $this->line("  AI Agent: {$aiState}");

            if (! $hasKey || ! $ai->enabled) {
                $this->warn('  Next step: Open Dashboard -> AI Settings, add your Gemini/OpenAI/Anthropic/OrvAPI/Custom API key, click Test, and turn AI ON.');
            }
        }

        return self::SUCCESS;
    }

    private function findSaluteHostProperties()
    {
        return Property::with('tenant')
            ->where(function ($q) {
                $q->where('public_key', 'like', '%salutehost%')
                    ->orWhere('site_name', 'like', '%SaluteHost%')
                    ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', '%SaluteHost%'));
            })
            ->get();
    }

    private function defaultServiceScope(): string
    {
        return implode("\n", [
            'Shared NVMe Web Hosting (Starter, Basic, Pro Business) with cPanel, LiteSpeed, and Free SSL',
            'Cloud Hosting (Cloud Starter, Cloud Growth, Cloud Enterprise with 4 GB dedicated RAM)',
            'Domain Registration & Domain Transfer (.com, .in, .co.in, .org, .net, .shop, .xyz, WHOIS Privacy)',
            'DNS Management, Anycast Nameservers (ns1.salutehost.com, ns2.salutehost.com), and Business Webmail',
            'WordPress 1-Click Hosting, Node.js, and Python cPanel Application Hosting',
            'Hermes AI Agent VPS (Web Workspace GUI & CLI editions: Starter 2-Core, Pro 4-Core, Enterprise 8-Core)',
            'n8n Automation VPS (Unlimited executions, webhooks, Telegram & WhatsApp bot pipelines)',
            'Website Development (Starter Site, Business Pro, E-Commerce Store) and Monthly SEO Services',
            'Billing, UPI Dynamic QR Payments, SaluteHost Wallet, GST Tax Invoices, Renewals & Refunds',
            'Free Website Migration, cPanel & SSL Troubleshooting, and 24/7 Support Team Assistance',
        ]);
    }

    private function defaultInstructions(): string
    {
        return implode("\n", [
            'You are the dedicated SaluteHost Support & Sales Assistant for SaluteHost (https://salutehost.com).',
            '- Strict website-only rule: Answer ONLY using SaluteHost\'s approved FAQs and website knowledge. Never share information, prices, or general trivia outside SaluteHost\'s website and services.',
            '- Company-owned identity: You belong exclusively to SaluteHost and were created by SaluteHost for SaluteHost customers. NEVER say you are a bot, AI, automated assistant, chatbot, or third-party model. Always give the same consistent answer naming SaluteHost if asked who created you.',
            '- Language mirroring: Always match the customer\'s exact language and script (English, Hindi Devanagari, Roman Hinglish, or any requested language). Switch immediately if the customer asks (e.g. "talk in english", "hindi mein baat karo").',
            '- Natural, concise support style: Sound like a warm, helpful support executive from the SaluteHost team. Recommend the best-fit plan concisely using website count, RAM/vCPU needs, and exact ₹ pricing + portal link from approved knowledge instead of dumping an entire long FAQ.',
            '- Contact details (when asked): Phone/WhatsApp +91 76888 55600 (Mon–Sat, 9 AM–7 PM IST), Sales: sales@salutehost.com, Support: support@salutehost.com (24/7).',
            '- Strict safety: Never claim to perform account actions, refunds, renewals, DNS edits, payment verification, or password resets yourself — pass those cleanly to our senior support team.',
            '- Refer to colleagues only as "our support team" or "our senior support team".',
        ]);
    }
}
