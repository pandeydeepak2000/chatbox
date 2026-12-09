<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\StaffNotification;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ConversationStateMachine as SM;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ChatboxFixtures;
use Tests\TestCase;

/**
 * Professional live chat lifecycle:
 *  - Joined / Left / Transferred / Closed / Reopened system notices
 *  - Polite notice if an agent joins, sends a quick reply, and then goes quiet
 *  - Handing back to assistant (resume-ai) immediately replies to waiting messages & handles follow-ups ("tm ai ho", "hello")
 *  - Resolved ticket + explicit resume-ai keeps conversation in assistant mode
 */
class LiveChatLifecycleTest extends TestCase
{
    use ChatboxFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCompanies();
        $this->travelTo(CarbonImmutable::parse('2026-12-09 17:35:00', 'Asia/Kolkata'));
    }

    public function test_agent_silence_shows_polite_wait_and_resume_ai_announces_left_and_replies_immediately(): void
    {
        [$token, $convId] = $this->startChat($this->siteA, 'hosting info needed');

        // Agent joins & writes 1 word ("helo")
        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/messages", ['content' => 'helo'])
            ->assertCreated();

        // Customer sends 3 unanswered messages while agent is quiet
        $this->say($this->siteA, $token, $convId, 'tm ai ho')->assertCreated()->assertJsonPath('bot_reply', null);
        $this->say($this->siteA, $token, $convId, 'hello')->assertCreated()->assertJsonPath('bot_reply', null);
        $this->say($this->siteA, $token, $convId, 'any respond')->assertCreated()->assertJsonPath('bot_reply', null);

        $waitNotices = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('metadata->event', 'agent_busy_wait')
            ->get();
        $this->assertCount(1, $waitNotices);
        $this->assertStringContainsString('received your messages', $waitNotices->first()->content);

        // 4th unanswered message does not spam the wait notice again
        $this->say($this->siteA, $token, $convId, 'bolo kuch')->assertCreated();
        $this->assertSame(1, Message::where('conversation_id', $convId)->where('metadata->event', 'agent_busy_wait')->count());

        // Staff hands conversation back to assistant ("Leave chat" / resume-ai)
        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/resume-ai")
            ->assertOk()
            ->assertJsonPath('data.handler', 'ai');

        $conv = Conversation::find($convId);
        $this->assertSame('ai', $conv->handler);
        $this->assertSame(SM::AUTO_HANDLING, $conv->support_state);

        // Customer sees "<Agent> has left the conversation." AND an immediate assistant reply
        $leftNotice = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('metadata->event', 'agent_left')
            ->first();
        $this->assertNotNull($leftNotice);
        $this->assertStringContainsString('Chandrika has left the conversation.', $leftNotice->content);

        $lastBot = Message::where('conversation_id', $convId)
            ->where('sender_type', 'bot')
            ->orderByDesc('seq')
            ->first();
        $this->assertNotNull($lastBot);
        $this->assertGreaterThan($leftNotice->seq, $lastBot->seq);

        // Subsequent customer messages ("tm ai ho" and "hello") are answered cleanly by the assistant
        $aiAsk = $this->say($this->siteA, $token, $convId, 'tm ai ho')->assertCreated();
        $this->assertNotNull($aiAsk->json('bot_reply'));
        $this->assertMatchesRegularExpression('/support assistant/i', (string) $aiAsk->json('bot_reply.content'));
        $this->assertDoesNotMatchRegularExpression('/\b(bot|ai)\b/i', (string) $aiAsk->json('bot_reply.content'));

        $helloAgain = $this->say($this->siteA, $token, $convId, 'hello')->assertCreated();
        $this->assertNotNull($helloAgain->json('bot_reply'));
        $this->assertStringContainsString('How can I help you', (string) $helloAgain->json('bot_reply.content'));
    }

    public function test_department_transfer_posts_clean_system_notice_without_exposing_admin(): void
    {
        $adminUser = User::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'AmbitionHost Admin',
            'email' => 'admin2@a.test',
            'password' => Hash::make('admin-pass-2'),
            'role' => 'admin',
        ]);
        $dept = Department::create([
            'property_id' => $this->siteA->id,
            'name' => 'Technical Support',
            'is_active' => true,
        ]);

        [$token, $convId] = $this->startChat($this->siteA, 'server issue');
        $this->actingAs($adminUser, 'sanctum')->postJson("/api/v1/chat/conversations/{$convId}/takeover")->assertOk();

        $this->actingAs($adminUser, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/transfer", ['department_id' => $dept->id])
            ->assertOk();

        $transferMsg = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('metadata->event', 'transferred')
            ->first();
        $this->assertNotNull($transferMsg);
        $this->assertSame('AmbitionHost Support transferred the conversation to Technical Support.', $transferMsg->content);
        $this->assertStringNotContainsStringIgnoringCase('admin', $transferMsg->content);
        $this->assertSame(SM::QUEUED_FOR_TEAM, Conversation::find($convId)->support_state);
    }

    public function test_agent_transfer_notifies_target_moves_to_assigned_and_new_agent_join_is_announced(): void
    {
        $secondAgent = User::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Rohan',
            'email' => 'rohan@a.test',
            'password' => Hash::make('rohan-pass-1'),
            'role' => 'agent',
        ]);

        [$token, $convId] = $this->startChat($this->siteA, 'billing help');
        $this->actingAs($this->agentA, 'sanctum')->postJson("/api/v1/chat/conversations/{$convId}/takeover")->assertOk();

        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/transfer", ['agent_id' => $secondAgent->id])
            ->assertOk();

        $conv = Conversation::find($convId);
        $this->assertSame(SM::AGENT_ASSIGNED, $conv->support_state);
        $this->assertSame($secondAgent->id, $conv->assigned_agent_id);

        $transferMsg = Message::where('conversation_id', $convId)
            ->where('metadata->event', 'transferred')
            ->first();
        $this->assertSame('Chandrika transferred the conversation to Rohan.', $transferMsg?->content);
        $this->assertTrue(StaffNotification::where('user_id', $secondAgent->id)->where('type', 'conversation.transferred')->exists());

        // When Rohan replies, Rohan joining is announced cleanly
        $this->actingAs($secondAgent, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/messages", ['content' => 'Hi, Rohan here to help!'])
            ->assertCreated();

        $joinMsgs = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('content', 'like', '%Rohan from the support team has joined the conversation.%')
            ->get();
        $this->assertCount(1, $joinMsgs);
    }

    public function test_closing_and_reopening_human_chat_posts_lifecycle_notices(): void
    {
        [$token, $convId] = $this->startChat($this->siteA, 'need assistance');
        $this->actingAs($this->agentA, 'sanctum')->postJson("/api/v1/chat/conversations/{$convId}/takeover")->assertOk();

        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/status", ['status' => 'closed'])
            ->assertOk();

        $closeMsg = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('metadata->event', 'closed')
            ->first();
        $this->assertNotNull($closeMsg);
        $this->assertSame('Chandrika has left the conversation. This conversation has been closed.', $closeMsg->content);
        $this->assertSame(SM::CLOSED, Conversation::find($convId)->support_state);

        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/status", ['status' => 'open'])
            ->assertOk();

        $reopenMsg = Message::where('conversation_id', $convId)
            ->where('sender_type', 'system')
            ->where('metadata->event', 'reopened')
            ->first();
        $this->assertNotNull($reopenMsg);
        $this->assertSame('This conversation has been reopened.', $reopenMsg->content);
    }

    public function test_resolved_ticket_with_explicit_resume_ai_keeps_assistant_active_on_new_customer_message(): void
    {
        [$token, $convId] = $this->startChat($this->siteA, 'talk to a human please');
        $this->runOutEscalationWindow();
        $ticket = Ticket::firstOrFail();

        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/tickets/{$ticket->id}/update", ['status' => 'resolved'])
            ->assertOk();

        $this->travel(5)->seconds();

        $this->actingAs($this->agentA, 'sanctum')
            ->postJson("/api/v1/chat/conversations/{$convId}/resume-ai")
            ->assertOk()
            ->assertJsonPath('data.handler', 'ai');

        $res = $this->say($this->siteA, $token, $convId, 'hello')->assertCreated();
        $this->assertNotNull($res->json('bot_reply'));
        $this->assertSame('ai', Conversation::find($convId)->handler);
        $this->assertSame('resolved', $ticket->fresh()->status);
    }
}
