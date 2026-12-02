<?php

namespace Tests\Feature;

use App\Console\Commands\SyncSaluteHostFaqs;
use App\Models\Conversation;
use App\Models\Faq;
use App\Models\Message;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\Ai\LlmResult;
use App\Services\Ai\SupportBot;
use App\Support\SearchText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ChatboxFixtures;
use Tests\TestCase;

/**
 * Customer-reported chat problems (26 Nov 2026 test videos):
 *  - "ai agent hosting me kya hai, agent se kya kar sakte hai" got the WEB HOSTING plans instead of the AI Agent VPS answer;
 *  - after opening in English, Hinglish follow-ups were still answered in English;
 *  - English-only FAQ text was sent to a Hinglish customer although the assistant could answer in their language.
 */
class ChatReplyQualityTest extends TestCase
{
    use ChatboxFixtures;
    use RefreshDatabase;

    private Property $salute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCompanies();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00', 'Asia/Kolkata'));

        $tenant = Tenant::create(['name' => 'SaluteHost', 'email' => 's@s.test', 'plan' => 'pro', 'status' => 'active']);
        $this->salute = Property::create(['tenant_id' => $tenant->id, 'site_name' => 'SaluteHost Web Portal', 'site_url' => 'https://salute.test', 'allowed_domains' => ['salute.test'], 'is_active' => true, 'identity_mode' => 'guest_only']);
        foreach ((new SyncSaluteHostFaqs())->getSaluteHostFaqs() as $f) {
            Faq::create(['property_id' => $this->salute->id, 'category' => $f['category'], 'question' => $f['question'], 'answer' => $f['answer'], 'order' => $f['order'], 'is_active' => true]);
        }
    }

    public function test_ai_agent_questions_match_the_ai_agent_faq_not_web_hosting(): void
    {
        $cases = [
            'ai agent' => 'Hermes AI Agent VPS',
            'ai agent hosting me kya hai, agent se kya kar sakte hai' => 'Hermes AI Agent VPS',
            'ai agent hosting kya hai' => 'Hermes AI Agent VPS',
            'web hosting plans' => 'web hosting plans',
            'hosting plans kya hai' => 'web hosting plans',
            'n8n automation vps' => 'n8n Automation VPS',
            // Buying questions get the price list / guided choice, not the step-by-step how-to.
            'i want domain' => 'domain prices',
            'mujhe domain chiaye' => 'domain prices',
            'cheapest domain' => 'domain prices',
            'domain price' => 'domain prices',
            'how to buy domain' => 'register a new domain',
            'i want to purchase hosting' => 'web hosting plans',
            'hermes plan price' => 'Hermes AI Agent VPS plans and prices',
            'n8n price' => 'n8n Automation VPS plans and prices',
            'website development cost' => 'build websites',
            'seo services' => 'SEO services',
        ];
        foreach ($cases as $ask => $expected) {
            $faq = SupportBot::faqMatch($this->salute, $ask);
            $this->assertNotNull($faq, "no FAQ for: {$ask}");
            $this->assertStringContainsStringIgnoringCase($expected, $faq->question, "wrong FAQ for: {$ask}");
        }
    }

    public function test_short_product_terms_are_kept_and_hinglish_fillers_are_not_search_terms(): void
    {
        $terms = SearchText::terms('ai agent se kya kar sakte hai');
        $this->assertContains('ai', $terms);
        $this->assertContains('agent', $terms);
        $this->assertNotContains('sakte', $terms);
    }

    public function test_reply_language_follows_the_customers_latest_message(): void
    {
        // As in the video: "ai agent" (FAQ answer), then "mujhe samajh nahi aaya" got an English clarification.
        [$token, $convId] = $this->startChat($this->salute, 'ai agent');
        $this->assertSame('en', Conversation::find($convId)->language);

        $this->say($this->salute, $token, $convId, 'mujhe samajh nahi aaya')->assertSuccessful();
        $this->assertSame('hi-Latn', Conversation::find($convId)->language);
        $last = Message::where('conversation_id', $convId)->where('sender_type', 'bot')->orderByDesc('seq')->value('content');
        $this->assertStringNotContainsString('Happy to help. Which service', (string) $last, 'Hinglish customer must not get the English clarification');

        // A short neutral word does not flip the language back to English.
        $this->say($this->salute, $token, $convId, 'vps')->assertSuccessful();
        $this->assertSame('hi-Latn', Conversation::find($convId)->language);

        // A clear English sentence switches back.
        $this->say($this->salute, $token, $convId, 'please explain the n8n automation plans in english')->assertSuccessful();
        $this->assertSame('en', Conversation::find($convId)->language);
    }

    public function test_english_faq_is_rephrased_by_the_assistant_for_a_hinglish_customer(): void
    {
        $fake = $this->enableAi($this->salute->tenant);
        $fake->respond(['action' => 'answer', 'reply' => 'Hermes AI Agent VPS ek dedicated server hai jo AI agents 24/7 chalata hai.', 'language' => 'hi-Latn', 'confidence' => 0.9, 'cited_ids' => ['x'], 'ticket_summary' => ['issue' => '', 'affected_service' => '', 'steps_tried' => '', 'results' => '', 'unresolved' => '']]);
        $fake->during = function () use ($fake) {
            preg_match('/<passage id="([^"]+)"/', end($fake->calls)['messages'][count(end($fake->calls)['messages']) - 1]['content'], $m);
            $fake->queue[0] = new LlmResult(array_merge($fake->queue[0]->data, ['cited_ids' => [$m[1] ?? 'none']]), 1200, 150, 0, 'end_turn', null, 'claude-opus-5-5');
        };

        [, $convId] = $this->startChat($this->salute, 'ai agent hosting me kya hai, agent se kya kar sakte hai');

        $this->assertCount(1, $fake->calls, 'the assistant answers in the customer language');
        $this->assertStringContainsString('Hermes AI Agent VPS', end($fake->calls)['messages'][count(end($fake->calls)['messages']) - 1]['content'], 'the approved FAQ is among the sources');
        $last = Message::where('conversation_id', $convId)->where('sender_type', 'bot')->orderByDesc('seq')->value('content');
        $this->assertStringContainsString('ek dedicated server', (string) $last);
    }

    public function test_english_customer_still_gets_the_faq_without_an_ai_call(): void
    {
        $fake = $this->enableAi($this->salute->tenant);
        [, $convId] = $this->startChat($this->salute, 'what is the hermes ai agent vps');

        $this->assertCount(0, $fake->calls);
        $last = Message::where('conversation_id', $convId)->where('sender_type', 'bot')->orderByDesc('seq')->first();
        $this->assertSame('faq', $last->metadata['source'] ?? null);
    }

    public function test_after_a_ticket_with_nobody_joined_the_assistant_keeps_answering(): void
    {
        // As in the screenshot: ticket created, then "mujhe domain chiaye" / "i want domain" got no reply at all.
        [$token, $convId] = $this->startChat($this->salute, 'discount chahiye talk to agent');
        $this->runOutEscalationWindow();
        $this->assertSame(1, \App\Models\Ticket::count());

        $r = $this->say($this->salute, $token, $convId, 'i want domain')->assertCreated();
        $this->assertStringContainsString('.com', (string) $r->json('bot_reply.content'));
        $this->assertStringContainsString('domain-search', (string) $r->json('bot_reply.content'));
        $this->assertSame(1, \App\Models\Ticket::count(), 'the open ticket stays, no second one');

        // Once a team member replies, the assistant stops again.
        $conv = Conversation::find($convId);
        $staff = \App\Models\User::create(['tenant_id' => $this->salute->tenant_id, 'name' => 'Support', 'email' => 'staff@s.test', 'password' => bcrypt('staff-pass-1'), 'role' => 'admin']);
        $this->actingAs($staff, 'sanctum')->postJson("/api/v1/chat/conversations/{$conv->id}/messages", ['content' => 'Hi, I am here to help.'])->assertSuccessful();
        $this->assertSame('human', $conv->fresh()->handler);
        $this->say($this->salute, $token, $convId, 'i want domain')->assertCreated()->assertJsonPath('bot_reply', null);
    }

    public function test_faqs_only_sync_updates_saluteHost_faqs_and_keeps_everything_else(): void
    {
        $custom = Faq::create(['property_id' => $this->salute->id, 'category' => 'Own', 'question' => 'Our office address?', 'answer' => 'Patna.', 'is_active' => true]);
        Faq::where('property_id', $this->salute->id)->where('question', 'like', 'What web hosting plans%')->update(['answer' => 'old text']);
        Faq::where('property_id', $this->salute->id)->where('question', 'like', 'Which domain extensions%')->delete();

        $this->artisan('salutehost:sync-faqs', ['--faqs-only' => true])->assertSuccessful();

        $this->assertNotNull($custom->fresh(), 'a FAQ the company wrote itself is kept');
        $this->assertStringContainsString('₹99/month', Faq::where('property_id', $this->salute->id)->where('question', 'like', 'What web hosting plans%')->value('answer'));
        $this->assertSame(1, Faq::where('property_id', $this->salute->id)->where('question', 'like', 'Which domain extensions%')->count());
    }

    public function test_customer_facing_texts_never_say_human(): void
    {
        $templates = (new \ReflectionClassConstant(SupportBot::class, 'T'))->getValue();
        foreach ($templates as $key => $langs) {
            foreach ($langs as $lang => $text) {
                $this->assertDoesNotMatchRegularExpression('/\bhuman\b|insaan|इंसान/iu', $text, "{$key}.{$lang}");
            }
        }

        $widget = file_get_contents(public_path('widget.js'));
        preg_match_all("/'[^'\\n]*'/", $widget, $strings);
        $visible = array_filter($strings[0], fn ($s) => preg_match('/\bhuman\b/i', $s));
        $this->assertSame([], array_values($visible), 'the widget never shows the word "human"');

        foreach ((new SyncSaluteHostFaqs())->getSaluteHostFaqs() as $f) {
            $this->assertDoesNotMatchRegularExpression('/\bhuman\b/i', $f['answer']);
        }
    }

    public function test_after_twelve_messages_with_the_assistant_the_team_takes_over_with_a_patience_note(): void
    {
        $asks = ['web hosting plans', 'n8n automation vps', 'domain price', 'how to buy domain', 'hermes plan price', 'seo services',
            'website development cost', 'n8n price', 'cheapest domain', 'i want to purchase hosting'];
        [$token, $convId] = $this->startChat($this->salute, 'hosting plans kya hai'); // message 1, then 10 more
        foreach ($asks as $q) {
            $this->travel(4)->seconds(); // a real customer's pace (the widget allows 20 messages a minute)
            $r = $this->say($this->salute, $token, $convId, $q)->assertCreated();
            $this->assertSame('faq', $r->json('bot_reply.metadata.source'), "answered from the FAQ: {$q}");
        }
        $this->assertSame(0, \App\Models\Escalation::count(), '11 messages: the assistant is still answering');

        $r = $this->say($this->salute, $token, $convId, 'web hosting plans')->assertCreated();
        $this->assertStringContainsString('Thank you for your patience. Our team will look into this personally', (string) $r->json('bot_reply.content'));
        $this->assertSame(1, \App\Models\Escalation::where('reason', 'message_limit')->count());

        // The ticket follows; afterwards the assistant does not jump back in - the team replies.
        $this->runOutEscalationWindow();
        $this->assertSame(1, \App\Models\Ticket::count());
        $this->say($this->salute, $token, $convId, 'i want domain')->assertCreated()->assertJsonPath('bot_reply', null);
    }

    public function test_the_patience_note_is_in_the_customers_language_and_also_ends_the_wait_after_a_ticket(): void
    {
        [$token, $convId] = $this->startChat($this->salute, 'discount chahiye talk to agent');
        $this->runOutEscalationWindow();
        for ($i = 0; $i < SupportBot::MESSAGE_LIMIT - 1; $i++) {
            $this->travel(20)->seconds(); // the widget refuses the same text 3 times within 15 s
            $this->say($this->salute, $token, $convId, 'mujhe domain chiaye')->assertCreated()->assertJsonPath('bot_reply.metadata.source', 'faq');
        }
        $this->travel(4)->seconds();
        $r = $this->say($this->salute, $token, $convId, 'mujhe hosting chahiye')->assertCreated();
        $this->assertStringContainsString('Aap thoda patience rakhiye, hamari team', (string) $r->json('bot_reply.content'));
        $this->assertSame(1, \App\Models\Ticket::count());

        $this->say($this->salute, $token, $convId, 'mujhe domain chiaye')->assertCreated()->assertJsonPath('bot_reply', null);
    }

    public function test_without_ai_a_hinglish_customer_still_gets_the_approved_faq(): void
    {
        [, $convId] = $this->startChat($this->salute, 'ai agent hosting me kya hai, agent se kya kar sakte hai');

        $last = Message::where('conversation_id', $convId)->where('sender_type', 'bot')->orderByDesc('seq')->first();
        $this->assertSame('faq', $last->metadata['source'] ?? null);
        $this->assertStringContainsString('Hermes AI Agent VPS', $last->content);
    }
}
