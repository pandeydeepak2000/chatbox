<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Services\Ai\BotTrainerService;
use Illuminate\Console\Command;

class TrainBotCommand extends Command
{
    protected $signature = 'chatbox:train-bot
        {property? : Website id, slug, public key or name}
        {--all : Train every active website}
        {--crawl : Crawl each website URL into approved knowledge first}
        {--force-instructions : Overwrite existing custom instructions and service scope}';

    protected $description = 'Train a dedicated website-scoped support assistant from each website\'s FAQs and approved knowledge';

    public function handle(): int
    {
        $arg = $this->argument('property');
        $all = (bool) $this->option('all');

        if ($arg) {
            $properties = Property::with('tenant')
                ->where('id', $arg)
                ->orWhere('slug', $arg)
                ->orWhere('public_key', $arg)
                ->orWhere('site_name', 'like', "%{$arg}%")
                ->get();
        } elseif ($all) {
            $properties = Property::with('tenant')->where('is_active', true)->get();
        } else {
            $active = Property::with('tenant')->where('is_active', true)->get();
            if ($active->count() === 1) {
                $properties = $active;
            } else {
                $this->error('Specify a website (id, slug, key or name) or pass --all.');

                return self::FAILURE;
            }
        }

        if ($properties->isEmpty()) {
            $this->error('No matching website found.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force-instructions');
        $crawl = (bool) $this->option('crawl');

        foreach ($properties as $property) {
            if ($crawl && ! empty($property->site_url)) {
                $this->line("Crawling {$property->site_name} ({$property->site_url})...");
                $this->call('chatbox:crawl-site', ['property' => $property->id]);
            }

            $summary = BotTrainerService::trainProperty($property, $force);
            $aiState = $summary['ai_enabled'] ? "ON ({$summary['provider']} / {$summary['model']})" : 'OFF';

            $this->info("Trained {$summary['brand']} ({$property->site_name})");
            $this->line("  Website URL: {$summary['site_url']}");
            $this->line("  FAQs in memory: {$summary['faqs_count']}");
            $this->line("  Approved knowledge docs: {$summary['knowledge_docs_count']}");
            $this->line('  Natural AI replies for FAQs: ' . ($summary['natural_ai_replies'] ? 'ON' : 'OFF'));
            $this->line("  AI Agent: {$aiState}");
        }

        return self::SUCCESS;
    }
}
