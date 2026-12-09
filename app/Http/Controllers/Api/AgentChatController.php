<?php

namespace App\Http\Controllers\Api;

use App\Events\MessageSent;
use App\Events\TypingEvent;
use App\Http\Controllers\Controller;
use App\Models\CannedResponse;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Escalation;
use App\Models\Message;
use App\Models\Property;
use App\Models\User;
use App\Models\Visitor;
use App\Services\AttachmentService;
use App\Services\Audit;
use App\Services\ConversationStateMachine;
use App\Services\Notifier;
use App\Services\TranscriptService;
use App\Services\WebhookService;
use App\Support\SafeText;
use App\Support\Spreadsheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgentChatController extends Controller
{
    /**
     * List conversations with live filters (unassigned, mine, all, closed).
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'property_id' => ['nullable', 'string', 'max:64'], 'filter' => ['nullable', 'string', 'max:20']]);
        $filter = $request->query('filter', 'all'); // all, unassigned, mine, closed
        $propertyId = $request->query('property_id');
        $search = $request->query('search');
        $search = $search !== null ? addcslashes($search, '%_\\') : null;

        $query = Conversation::with([
            'visitor',
            'department',
            'assignedAgent',
            'latestMessage',
        ])->withCount(['messages as unread_count' => function ($q) {
            $q->where('sender_type', 'visitor')->where('is_read', false);
        }]);

        // Tenant scope (super admin sees all, others see tenant properties)
        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        // Website-specific staff only see their assigned websites.
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted);
        }

        if (! empty($propertyId)) {
            $query->where('property_id', $propertyId);
        }

        // Apply tab filters
        match ($filter) {
            'unassigned' => $query->where(function ($q) {
                $q->whereNull('assigned_agent_id')->orWhere('status', 'unassigned');
            })->where('status', '!=', 'closed'),

            'mine' => $query->where('assigned_agent_id', $user->id)
                ->where('status', '!=', 'closed'),

            'closed' => $query->where('status', 'closed'),

            default => $query->where('status', '!=', 'closed'),
        };

        // Search in visitor name/email or message content
        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('visitor', function ($vq) use ($search) {
                    $vq->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })->orWhereHas('messages', function ($mq) use ($search) {
                    $mq->where('content', 'like', "%{$search}%");
                });
            });
        }

        $conversations = $query->orderByDesc('last_message_at')->paginate(25);

        return response()->json([
            'success' => true,
            'data' => $conversations,
        ]);
    }

    /**
     * Show single conversation with complete message history and visitor intel.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        $conversation->load(['visitor', 'department', 'assignedAgent', 'property']);
        // Latest 300 messages only, so a flooded chat cannot exhaust memory when staff open it.
        $latest = $conversation->messages()->reorder()->orderByDesc('seq')->limit(300)->with('sender')->get();
        $conversation->setRelation('messages', $latest->sortBy('seq')->values());

        $openTicket = \App\Models\Ticket::where('open_conversation_id', $conversation->id)->first();
        // The visitor's lead (if any) for the side panel.
        $lead = \App\Models\Lead::visibleTo($user)->where('leads.visitor_id', $conversation->visitor_id)->first();
        $data = $conversation->toArray();
        $data['open_ticket'] = $openTicket ? ['id' => $openTicket->id, 'reference' => $openTicket->reference, 'status' => $openTicket->status] : null;
        // Security S17: show staff whether the customer's e-mail was confirmed with an e-mailed code.
        $data['customer_verified'] = $conversation->customer_account_id
            ? (bool) \App\Models\CustomerAccount::whereKey($conversation->customer_account_id)->value('email_verified_at')
            : false;
        $data['lead'] = $lead ? ['id' => $lead->id, 'reference' => $lead->reference, 'status' => $lead->status, 'status_label' => \App\Models\Lead::STATUSES[$lead->status] ?? $lead->status] : null;

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /** Format staff display name for chat widget (replaces "Admin" with configured or friendly name). */
    public static function formatAgentDisplayName(?User $user, ?\App\Models\Property $property = null): string
    {
        $customName = $property?->widget_config['staff_label'] ?? $property?->widget_config['agent_name'] ?? null;
        $name = trim((string) ($user?->name ?? ''));

        // If the user's name is "SaluteHost Admin" or contains "Admin"
        if ($name === '' || preg_match('/\badmin\b/i', $name)) {
            if (! empty($customName) && ! preg_match('/\badmin\b/i', $customName)) {
                return $customName;
            }
            $brand = $property ? \App\Services\Ai\SupportBot::brand($property) : 'Support';

            return "{$brand} Support";
        }

        return $customName ?: $name;
    }

    /**
     * Send an agent response in the conversation.
     */
    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'message_type' => ['nullable', 'string', 'in:text,image,file'],
            'attachment_id' => ['nullable', 'string', 'max:64'],
            'attachment_url' => ['nullable', 'string', 'max:2000'],
        ]);

        $content = SafeText::message($validated['content']);
        if ($content === '') {
            return response()->json(['success' => false, 'message' => 'Message cannot be empty.'], 422);
        }

        $conversation->loadMissing('property');
        [$attachmentRef, $attachmentType] = AttachmentService::resolveForMessage(
            $validated['attachment_id'] ?? null,
            $validated['attachment_url'] ?? null,
            $conversation,
            'user',
            $user->id
        );

        // Auto-assign to responding agent if unassigned
        $justJoined = false;
        if (empty($conversation->assigned_agent_id)) {
            $conversation->assigned_agent_id = $user->id;
            if ($conversation->status === 'unassigned') {
                $conversation->status = 'open';
            }
            $justJoined = true;
        }

        $conversation->last_message_at = now();
        $conversation->save();

        // The first staff reply joins the chat: one consistent announcement (same code path as Take over).
        \App\Services\ConversationService::announceJoin($conversation, $user, 'staff_reply');

        // Stored as plain text; the widget and dashboard escape on render (audit B2).
        $openTicket = \App\Models\Ticket::where('open_conversation_id', $conversation->id)->first();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'ticket_id' => $openTicket?->id,
            'sender_type' => 'agent',
            'sender_id' => $user->id,
            'message_type' => $attachmentType ?? 'text',
            'content' => $content,
            'attachment_url' => $attachmentRef,
            'is_read' => true,
        ]);

        $message->load('sender');

        // A human replied: AI stops for this conversation; sales SLA and ticket state are updated.
        \App\Services\ConversationService::recordHumanReply($conversation, $user);
        if ($openTicket) {
            \App\Services\TicketService::staffReplied($openTicket, $user, $message);
        }

        $this->safeBroadcast(fn () => broadcast(new MessageSent($message))->toOthers());

        return response()->json([
            'success' => true,
            'data' => $message,
        ], 201);
    }

    /**
     * Assign conversation to an agent.
     */
    public function assign(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        $validated = $request->validate([
            'agent_id' => ['nullable', 'string'],
        ]);

        $targetAgentId = $validated['agent_id'] ?? $user->id;
        // The assignee must belong to the same company as the conversation (audit H3).
        if (! $this->agentBelongsToConversationTenant($targetAgentId, $conversation)) {
            return $this->invalidField('agent_id', 'The selected agent is invalid.');
        }
        $prevAgentId = $conversation->assigned_agent_id;

        $conversation->update([
            'assigned_agent_id' => $targetAgentId,
            'status' => $conversation->status === 'unassigned' ? 'open' : $conversation->status,
        ]);

        if ($prevAgentId !== $targetAgentId) {
            // Assigned is not joined: the customer only hears "assigned" (once) until that person really takes part.
            \App\Services\ConversationService::announceAssigned($conversation->fresh(), $user);
        }

        return response()->json([
            'success' => true,
            'message' => 'Conversation assigned.',
            'data' => $conversation->load('assignedAgent'),
        ]);
    }

    /**
     * Update conversation status (open, pending, closed).
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);
        $conversation->loadMissing('property.tenant', 'assignedAgent');

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:unassigned,open,pending,closed'],
        ]);

        $prevStatus = $conversation->status;
        $wasHuman = $conversation->handler === 'human'
            || in_array($conversation->support_state, [
                ConversationStateMachine::AGENT_ACTIVE,
                ConversationStateMachine::AGENT_ASSIGNED,
                ConversationStateMachine::WAITING_FOR_CUSTOMER,
            ], true);

        $status = $validated['status'];
        $closedAt = $status === 'closed' ? now() : null;

        $conversation->update([
            'status' => $status,
            'closed_at' => $closedAt,
        ]);

        if ($status === 'closed') {
            if ($prevStatus !== 'closed') {
                Escalation::where('conversation_id', $conversation->id)
                    ->where('status', 'waiting')
                    ->update([
                        'status' => 'cancelled',
                        'open_key' => null,
                        'finalized_at' => now(),
                        'finalized_via' => 'closed',
                    ]);
                ConversationStateMachine::moveTo($conversation, ConversationStateMachine::CLOSED, $user, 'closed');
                $displayName = self::formatAgentDisplayName($conversation->assignedAgent ?? $user, $conversation->property);
                $closeMsg = Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_type' => 'system',
                    'sender_id' => $user->id,
                    'message_type' => 'text',
                    'is_automated' => true,
                    'content' => $wasHuman
                        ? "{$displayName} has left the conversation. This conversation has been closed."
                        : 'This conversation has been closed.',
                    'metadata' => ['event' => 'closed', 'agent_left' => $wasHuman],
                    'is_read' => true,
                ]);
                $this->safeBroadcast(fn () => broadcast(new MessageSent($closeMsg))->toOthers());
            }

            WebhookService::dispatch($conversation->property, 'conversation.closed', [
                'conversation_id' => $conversation->id,
                'closed_by' => $user->name,
                'visitor' => [
                    'id' => $conversation->visitor_id,
                    'name' => $conversation->visitor?->name,
                ],
            ]);
        } elseif ($prevStatus === 'closed' && $status === 'open') {
            $targetState = $conversation->handler === 'human'
                ? ConversationStateMachine::AGENT_ACTIVE
                : ConversationStateMachine::AUTO_HANDLING;
            ConversationStateMachine::moveTo($conversation, $targetState, $user, 'reopened');
            $reopenMsg = Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => 'system',
                'sender_id' => $user->id,
                'message_type' => 'text',
                'is_automated' => true,
                'content' => 'This conversation has been reopened.',
                'metadata' => ['event' => 'reopened'],
                'is_read' => true,
            ]);
            $this->safeBroadcast(fn () => broadcast(new MessageSent($reopenMsg))->toOthers());
        }

        return response()->json([
            'success' => true,
            'message' => 'Conversation status updated to ' . $status,
            'data' => $conversation,
        ]);
    }

    /**
     * Transfer conversation to another department or agent.
     */
    public function transfer(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);
        $conversation->loadMissing('property.tenant', 'department', 'assignedAgent');

        $validated = $request->validate([
            'department_id' => ['nullable', 'string'],
            'agent_id' => ['nullable', 'string'],
        ]);

        // Department must belong to the conversation's website, agent to its company (audit H3).
        if (! empty($validated['department_id'])
            && ! Department::where('id', $validated['department_id'])->where('property_id', $conversation->property_id)->exists()) {
            return $this->invalidField('department_id', 'The selected department is invalid.');
        }
        if (! empty($validated['agent_id']) && ! $this->agentBelongsToConversationTenant($validated['agent_id'], $conversation)) {
            return $this->invalidField('agent_id', 'The selected agent is invalid.');
        }

        $updates = [];
        if (array_key_exists('department_id', $validated)) {
            $updates['department_id'] = $validated['department_id'];
        }
        if (array_key_exists('agent_id', $validated)) {
            $updates['assigned_agent_id'] = $validated['agent_id'];
            if ($validated['agent_id'] && $conversation->status === 'unassigned') {
                $updates['status'] = 'open';
            }
        }

        if (! empty($updates)) {
            $conversation->update($updates);
        }

        $targetDept = ! empty($validated['department_id']) ? Department::find($validated['department_id']) : null;
        $targetAgent = ! empty($validated['agent_id']) ? User::find($validated['agent_id']) : null;

        if ($targetAgent && $targetAgent->id !== $user->id) {
            ConversationStateMachine::moveTo($conversation, ConversationStateMachine::AGENT_ASSIGNED, $user, 'transferred');
            Notifier::toUsers(
                collect([$targetAgent]),
                'conversation.transferred',
                'Conversation transferred to you',
                $conversation->visitor?->email ?: $conversation->visitor?->name ?: 'Customer conversation',
                ['conversation_id' => $conversation->id]
            );
        } elseif ($targetDept && empty($validated['agent_id']) && $conversation->support_state === ConversationStateMachine::AGENT_ACTIVE) {
            ConversationStateMachine::moveTo($conversation, ConversationStateMachine::QUEUED_FOR_TEAM, $user, 'transferred_department');
        }

        if ($targetAgent || $targetDept) {
            $actorName = self::formatAgentDisplayName($user, $conversation->property);
            $targetAgentName = $targetAgent ? self::formatAgentDisplayName($targetAgent, $conversation->property) : null;
            $targetDeptName = $targetDept?->name;

            if ($targetAgentName && $targetDeptName) {
                $transferText = "{$actorName} transferred the conversation to {$targetAgentName} ({$targetDeptName}).";
            } elseif ($targetAgentName) {
                $transferText = "{$actorName} transferred the conversation to {$targetAgentName}.";
            } else {
                $transferText = "{$actorName} transferred the conversation to {$targetDeptName}.";
            }

            $transferMsg = Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => 'system',
                'sender_id' => $user->id,
                'message_type' => 'text',
                'is_automated' => true,
                'content' => $transferText,
                'metadata' => [
                    'event' => 'transferred',
                    'department_id' => $targetDept?->id,
                    'agent_id' => $targetAgent?->id,
                ],
                'is_read' => true,
            ]);
            $this->safeBroadcast(fn () => broadcast(new MessageSent($transferMsg))->toOthers());
            Audit::record('conversation.transferred', $conversation, [
                'department_id' => $targetDept?->id,
                'agent_id' => $targetAgent?->id,
            ], $user, $conversation->property?->tenant_id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Conversation transferred.',
            'data' => $conversation->load(['department', 'assignedAgent']),
        ]);
    }

    /**
     * Mark all visitor messages in conversation as read.
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'visitor')
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Messages marked as read.',
        ]);
    }

    /**
     * Agent typing indicator trigger.
     */
    public function typing(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        $validated = $request->validate([
            'is_typing' => ['required', 'boolean'],
        ]);

        // Realtime is optional on cPanel; an unreachable server must not cause a 500 (audit B3).
        $this->safeBroadcast(fn () => broadcast(new TypingEvent(
            $conversation->id,
            'agent',
            $user->name,
            $validated['is_typing']
        ))->toOthers());

        return response()->json(['success' => true]);
    }

    /**
     * Fetch canned responses for quick keyboard shortcuts (/greet, /pricing, etc.)
     */
    public function cannedResponses(Request $request): JsonResponse
    {
        $user = $request->user();
        $propertyId = $request->query('property_id');

        $query = CannedResponse::query();

        // Tenant scope is applied first and always (audit H2); property_id only narrows it.
        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }
        if (! empty($propertyId)) {
            $query->where('property_id', $propertyId);
        }

        $responses = $query->orderBy('shortcut')->get();

        return response()->json([
            'success' => true,
            'data' => $responses,
        ]);
    }

    /**
     * Dashboard live metrics and KPIs.
     */
    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();
        $convQuery = Conversation::query();
        $visQuery = Visitor::query();
        $userQuery = User::where('role', '!=', 'super_admin');

        if (! $user->isSuperAdmin()) {
            $convQuery->whereHas('property', fn($q) => $q->where('tenant_id', $user->tenant_id));
            $visQuery->whereHas('property', fn($q) => $q->where('tenant_id', $user->tenant_id));
            $userQuery->where('tenant_id', $user->tenant_id);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'total_conversations' => (clone $convQuery)->count(),
                'open_conversations' => (clone $convQuery)->whereIn('status', ['unassigned', 'open', 'pending'])->count(),
                'unassigned_conversations' => (clone $convQuery)->where('status', 'unassigned')->count(),
                'closed_conversations' => (clone $convQuery)->where('status', 'closed')->count(),
                'total_visitors' => $visQuery->count(),
                'online_agents' => $userQuery->where('is_online', true)->count(),
            ],
        ]);
    }

    /**
     * Save a new canned response shortcut.
     */
    public function storeCannedResponse(Request $request, string $propertyId): JsonResponse
    {
        $user = $request->user();
        $property = Property::where('id', $propertyId);
        if (! $user->isSuperAdmin()) {
            $property->where('tenant_id', $user->tenant_id);
        }
        $prop = $property->firstOrFail();

        $validated = $request->validate([
            'shortcut' => ['required', 'string', 'max:50'],
            'content' => ['required', 'string', 'max:2000'],
        ]);

        $shortcut = str_starts_with($validated['shortcut'], '/') ? $validated['shortcut'] : '/' . $validated['shortcut'];

        $canned = CannedResponse::updateOrCreate(
            ['property_id' => $prop->id, 'shortcut' => $shortcut],
            ['content' => $validated['content'], 'created_by' => $user->id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Canned response saved.',
            'data' => $canned,
        ], 201);
    }

    /**
     * Delete canned response shortcut.
     */
    public function destroyCannedResponse(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $canned = CannedResponse::where('id', $id);
        if (! $user->isSuperAdmin()) {
            $canned->whereHas('property', fn($q) => $q->where('tenant_id', $user->tenant_id));
        }
        $canned = $canned->firstOrFail();
        $canned->delete();

        return response()->json([
            'success' => true,
            'message' => 'Canned response deleted.',
        ]);
    }

    /**
     * List CRM Leads (Visitors captured with inquiries/contacts).
     */
    public function leads(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:30'], 'property_id' => ['nullable', 'string', 'max:64']]);
        $search = $request->query('search');
        $search = $search !== null ? addcslashes($search, '%_\\') : null;
        $status = $request->query('status');
        $propertyId = $request->query('property_id');

        $query = Visitor::with(['property', 'conversations.messages' => function ($q) {
            $q->latest()->limit(1);
        }])->orderBy('created_at', 'desc');

        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }

        if (! empty($propertyId)) {
            $query->where('property_id', $propertyId);
        }

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%");
            });
        }

        // Filter in SQL, before pagination, so counts and pages are correct (audit M5).
        if (! empty($status)) {
            $query->where(function ($q) use ($status) {
                $q->where('metadata->lead_status', $status);
                if ($status === 'new') {
                    $q->orWhereNull('metadata')->orWhereNull('metadata->lead_status');
                }
            });
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $leads = $query->paginate($perPage);

        $data = collect($leads->items())->map(function ($visitor) {
            $meta = $visitor->metadata ?? [];
            $latestConv = $visitor->conversations->first();
            $latestMsg = $latestConv?->messages?->first()?->content;

            return [
                'id' => $visitor->id,
                'name' => $visitor->name ?: 'Anonymous Visitor',
                'email' => $visitor->email,
                'phone' => $visitor->phone,
                'city' => $visitor->city,
                'country_code' => $visitor->country_code,
                'ip_address' => $visitor->ip_address,
                'browser' => $visitor->browser,
                'os' => $visitor->os,
                'current_page_url' => $visitor->current_page_url,
                'lead_status' => $meta['lead_status'] ?? 'new',
                'lead_notes' => $meta['lead_notes'] ?? '',
                'initial_inquiry' => $meta['initial_inquiry'] ?? $latestMsg ?? 'No inquiry recorded',
                'property_name' => $visitor->property?->site_name,
                'property_id' => $visitor->property_id,
                'conversation_id' => $latestConv?->id,
                'created_at' => $visitor->created_at?->toIso8601String(),
                'last_seen_at' => $visitor->last_seen_at?->toIso8601String(),
            ];
        });


        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'total' => $leads->total(),
                'current_page' => $leads->currentPage(),
                'last_page' => $leads->lastPage(),
            ],
        ]);
    }

    /**
     * Update CRM Lead Status and Notes.
     */
    public function updateLead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $query = Visitor::where('id', $id);

        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }

        $visitor = $query->firstOrFail();

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'lead_status' => ['nullable', 'string', 'in:new,contacted,qualified,converted,lost'],
            'lead_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (isset($validated['name'])) {
            $visitor->name = SafeText::field($validated['name']);
        }
        if (isset($validated['email'])) {
            $visitor->email = mb_strtolower(trim($validated['email']));
        }
        if (isset($validated['phone'])) {
            $visitor->phone = SafeText::field($validated['phone'], 50);
        }

        $meta = $visitor->metadata ?? [];
        if (isset($validated['lead_status'])) {
            $meta['lead_status'] = $validated['lead_status'];
        }
        if (isset($validated['lead_notes'])) {
            $meta['lead_notes'] = $validated['lead_notes'];
        }

        $visitor->metadata = $meta;
        $visitor->save();

        return response()->json([
            'success' => true,
            'message' => 'Lead updated successfully.',
            'data' => $visitor,
        ]);
    }

    /**
     * Delete Lead.
     */
    public function deleteLead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $query = Visitor::where('id', $id);

        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }

        $visitor = $query->firstOrFail();
        Audit::record('lead.deleted', $visitor, ['property_id' => $visitor->property_id], tenantId: $visitor->property?->tenant_id);
        $visitor->delete();

        return response()->json([
            'success' => true,
            'message' => 'Lead deleted successfully.',
        ]);
    }

    /**
     * Toggle Block/Unblock Spammer Visitor (Security Hardening).
     */
    public function toggleBlockVisitor(Request $request, string $visitorId): JsonResponse
    {
        $user = $request->user();
        $query = Visitor::where('id', $visitorId);
        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', fn($q) => $q->where('tenant_id', $user->tenant_id));
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }
        $visitor = $query->firstOrFail();
        $visitor->is_blocked = ! $visitor->is_blocked;
        $visitor->save();
        Audit::record($visitor->is_blocked ? 'visitor.blocked' : 'visitor.unblocked', $visitor, [], tenantId: $visitor->property?->tenant_id);

        return response()->json([
            'success' => true,
            'message' => $visitor->is_blocked ? 'Visitor blocked successfully.' : 'Visitor unblocked.',
            'is_blocked' => $visitor->is_blocked,
        ]);
    }

    /** Realtime is optional on cPanel: a failing broadcast must never break the request. */
    private function safeBroadcast(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::debug('Realtime broadcast skipped: ' . $e->getMessage());
        }
    }

    private function agentBelongsToConversationTenant(string $agentId, Conversation $conversation): bool
    {
        $tenantId = $conversation->property()->value('tenant_id');

        return User::where('id', $agentId)->where('tenant_id', $tenantId)->exists();
    }

    private function invalidField(string $field, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    /**
     * Find conversation and verify tenant authorization.
     */
    private function findAuthorizedConversation(User $user, string $id): Conversation
    {
        $query = Conversation::where('id', $id);

        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted);
        }

        return $query->firstOrFail();
    }

    /**
     * Upload screenshot or file attachment from agent inbox.
     */
    public function uploadAttachment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:' . (int) config('chatbox.attachments.max_kb', 10240)],
            'conversation_id' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $tenantId = $user->tenant_id;
        $propertyId = null;
        if (! empty($validated['conversation_id'])) {
            $conversation = $this->findAuthorizedConversation($user, $validated['conversation_id']);
            $propertyId = $conversation->property_id;
            $tenantId = $conversation->property()->value('tenant_id');
        }
        if (! $tenantId) {
            return $this->invalidField('conversation_id', 'conversation_id is required for platform administrators.');
        }

        // Private storage + content sniffing (audit C4/H9).
        $attachment = AttachmentService::store($request->file('file'), $tenantId, $propertyId, 'user', $user->id);

        return response()->json([
            'success' => true,
            'attachment_id' => $attachment->id,
            'url' => $attachment->signedUrl(),
            'file_name' => $attachment->original_name,
            'message_type' => $attachment->isImage() ? 'image' : 'file',
        ]);
    }

    /**
     * Send chat transcript from agent inbox to customer or email.
     */
    public function sendTranscript(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = $this->findAuthorizedConversation($user, $id);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $result = TranscriptService::sendTranscript($conversation, $validated['email']);

        return response()->json($result);
    }

    /**
     * Export captured CRM leads to formatted CSV.
     */
    public function exportLeads(Request $request): StreamedResponse
    {
        $user = $request->user();
        $query = Visitor::with(['property', 'conversations.messages' => function ($q) {
            $q->latest()->limit(1);
        }])->orderBy('created_at', 'desc');

        if (! $user->isSuperAdmin()) {
            $query->whereHas('property', function ($q) use ($user) {
                $q->where('tenant_id', $user->tenant_id);
            });
        }
        if (($restricted = $user->restrictedPropertyIds()) !== null) {
            $query->whereIn('property_id', $restricted); // agents limited to some websites
        }

        Audit::record('crm.leads.exported', null, ['format' => 'csv', 'rows' => (clone $query)->count()]);

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="chatbox_leads_' . date('Y-m-d_His') . '.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF"); // UTF-8 BOM
            fputcsv($handle, [
                'Lead ID',
                'Name',
                'Email',
                'Phone',
                'Initial Inquiry / Latest Message',
                'Lead Stage',
                'Property / Website',
                'City',
                'Country',
                'IP Address',
                'Browser',
                'OS',
                'Landing Page URL',
                'Date Captured',
            ]);

            $query->chunk(500, function ($leads) use ($handle) {
            foreach ($leads as $visitor) {
                $meta = $visitor->metadata ?? [];
                $latestConv = $visitor->conversations->first();
                $latestMsg = $latestConv?->messages?->first()?->content;

                // Every cell is neutralised against formula injection (audit M1).
                fputcsv($handle, Spreadsheet::row([
                    $visitor->id,
                    $visitor->name ?: 'Anonymous',
                    $visitor->email ?: 'N/A',
                    $visitor->phone ?: 'N/A',
                    $meta['initial_inquiry'] ?? $latestMsg ?? '',
                    strtoupper($meta['lead_status'] ?? 'NEW'),
                    $visitor->property?->site_name ?? 'Website',
                    $visitor->city ?: '',
                    $visitor->country_code ?: '',
                    $visitor->ip_address ?: '',
                    $visitor->browser ?: '',
                    $visitor->os ?: '',
                    $visitor->current_page_url ?: '',
                    $visitor->created_at ? $visitor->created_at->format('Y-m-d H:i:s') : '',
                ]));
            }
            });
            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Send test ping to verify Webhook URL.
     */
    public function testWebhook(Request $request, string $propertyId): JsonResponse
    {
        $user = $request->user();
        $property = Property::where('id', $propertyId);
        if (! $user->isSuperAdmin()) {
            $property->where('tenant_id', $user->tenant_id);
        }
        $prop = $property->firstOrFail();

        $validated = $request->validate([
            'webhook_url' => ['required', 'url', 'max:500'],
            'webhook_secret' => ['nullable', 'string', 'max:100'],
        ]);

        // SSRF-guarded inside WebhookService (audit H4). A blank secret means "use the saved one".
        $result = WebhookService::testPing($validated['webhook_url'], ($validated['webhook_secret'] ?? null) ?: $prop->effectiveWebhookSecret());
        Audit::record('property.webhook_tested', $prop, ['url_host' => parse_url($validated['webhook_url'], PHP_URL_HOST), 'success' => $result['success']]);

        return response()->json($result);
    }
}
