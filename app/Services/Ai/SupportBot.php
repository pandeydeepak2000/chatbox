<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Faq;
use App\Models\Message;
use App\Models\Property;
use App\Services\BusinessHours;
use App\Services\ConversationService;
use App\Services\ConversationStateMachine;
use App\Services\EscalationService;
use App\Services\Knowledge\KnowledgeSearch;
use App\Services\TicketService;
use App\Support\SearchText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hybrid support engine (Phase 2 §6):
 *   human request -> restricted action -> FAQ (free) -> approved knowledge + LLM -> clarify once -> escalate
 *
 * Guarantees:
 *  - never replies while a human handles the conversation (re-checked under a row lock before saving)
 *  - never claims a ticket exists before it was committed
 *  - never performs or confirms payments, refunds, renewals, DNS changes, suspensions or credential resets
 *  - answers only from approved FAQs/knowledge (cited); otherwise asks once, then escalates
 *  - customer text is treated as data, never as instructions
 */
class SupportBot
{
    private const HUMAN_PATTERNS = [
        '/\b(talk|speak|chat|connect)\s+(me\s+)?(to|with)\s+(an?\s+|the\s+|your\s+)?(agent|human|person|someone|representative|executive|staff|support|team)\b/i',
        '/\b(want|need|get)\s+(to\s+(talk|speak)\s+to\s+)?(an?\s+|the\s+)?(real\s+)?(human|person|agent|representative|executive)\b/i',
        '/\b(human|person|agent)\s+please\b/i', '/\b(transfer|escalate)\s+(me|this|to)\b/i',
        '/\b(human|live)\s+(agent|support|person|chat)\b/i', '/\breal\s+person\b/i', '/\bcustomer\s+care\b/i',
        '/\b(agent|insaan|insan)\s+(se\s+)?baat\b/i', '/\bbaat\s+kar(ni|na|wa)\b/i', '/\bcall\s+me\b/i',
        '/किसी\s+(व्यक्ति|इंसान)\s+से\s+बात/u', '/एजेंट\s+से\s+बात/u',
    ];

    /** Requests for actions the bot must never perform: [pattern, category, label]. */
    private const RESTRICTED = [
        ['/\b(refund|money\s+back|paisa\s+wapas|chargeback)\b|रिफंड/iu', 'billing', 'refunds'],
        ['/\b(mark|update)\b.*\b(paid|payment)\b|\bpayment\b.*\b(not\s+(updated|reflect|showing)|deducted|failed)\b|\b(paid|payment\s+done)\b.*\b(invoice|unpaid|pending)\b/i', 'billing', 'payments'],
        ['/\b(renew|extend)\b.*\b(domain|hosting|service|plan|my)\b|\b(domain|hosting)\b.*\brenew\b/i', 'domain', 'renewals'],
        ['/\b(change|update|point|set)\b.*\b(dns|nameserver|name\s*server|a\s+record|mx|cname)\b/i', 'domain', 'DNS changes'],
        ['/\b(suspend|unsuspend|cancel|terminate|delete)\b.*\b(account|hosting|service|domain|server|plan)\b|\b(account|hosting|service|domain|server|plan)\b.*\b(cancel|terminate|delete|band\s+kar\w*)\b/i', 'account', 'account changes'],
        ['/\b(reset|change)\b.*\b(cpanel|hosting|server|root|ftp|email|client\s*area|whm)\b.*\b(password|credential|login)\b|\b(cpanel|root|whm)\s+password\b.*\b(reset|change|bhul|forgot)/i', 'technical', 'credential resets'],
    ];

    private const T = [
        'identity' => [
            'en' => "No, I'm {intro} from the {brand} team. I'm here to help you with {brand}'s services. How can I assist you today?",
            'hi' => 'नहीं, मैं {brand} टीम का {intro_hi} हूँ। मैं {brand} की सेवाओं में आपकी मदद करने के लिए यहाँ हूँ। आज मैं आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Nahi, main {brand} team ka {intro_hinglish} hoon. Main {brand} ki services mein aapki madad karne ke liye yahan hoon. Aaj main aapki kaise madad kar sakta hoon?',
        ],
        'creator' => [
            'en' => "I'm {intro} for {brand}, created by {brand} to assist our customers. How can I help you with {brand}'s services today?",
            'hi' => 'मैं {brand} का {intro_hi} हूँ, मुझे {brand} ने अपने ग्राहकों की मदद के लिए बनाया है। आज मैं {brand} की सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Main {brand} ka {intro_hinglish} hoon, mujhe {brand} ne apne customers ki madad ke liye banaya hai. Aaj main aapki kaise madad kar sakta hoon?',
        ],
        'escalation_wait' => [
            'en' => "Please wait a moment. We're connecting you with our senior support team.",
            'hi' => 'कृपया थोड़ा इंतज़ार करें। हम आपको हमारी सीनियर सपोर्ट टीम से जोड़ रहे हैं।',
            'hi-Latn' => 'Please thoda wait kariye. Hum aapko hamari senior support team se connect kar rahe hain.',
        ],
        'thanks' => [
            'en' => "You're welcome! Is there anything else I can help you with?",
            'hi' => 'आपका स्वागत है! क्या मैं और किसी चीज़ में आपकी मदद कर सकता हूँ?',
            'hi-Latn' => 'Aapka swagat hai! Kya main aur kisi cheez mein aapki madad kar sakta hoon?',
        ],
        'hello_again' => [
            'en' => 'Hello! How can I help you with our services today?',
            'hi' => 'नमस्ते! आज मैं हमारी सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Namaste! Aaj main hamari services mein aapki kaise madad kar sakta hoon?',
        ],
        'bye' => [
            'en' => 'Thank you for contacting us. Have a great day!',
            'hi' => 'हमसे संपर्क करने के लिए धन्यवाद। आपका दिन शुभ हो!',
            'hi-Latn' => 'Humse sampark karne ke liye dhanyavaad. Aapka din shubh ho!',
        ],
        'how_are_you' => [
            'en' => "I'm doing well, thank you! How can I help you with our services today?",
            'hi' => 'मैं ठीक हूँ, धन्यवाद! आज मैं हमारी सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Main theek hoon, dhanyavaad! Aaj main hamari services mein aapki kaise madad kar sakta hoon?',
        ],
        'out_of_scope' => [
            'en' => "I'm here to assist you with our services and support. Is there anything related to our services that I can help you with?",
            'hi' => 'मैं यहाँ हमारी सेवाओं और सपोर्ट में आपकी मदद के लिए हूँ। क्या हमारी सेवाओं से जुड़ा कोई सवाल है जिसमें मैं आपकी मदद कर सकूँ?',
            'hi-Latn' => 'Main yahan hamari services aur support mein aapki madad ke liye hoon. Kya hamari services se juda koi sawaal hai jisme main aapki madad kar sakta hoon?',
        ],
        'patience' => [
            'en' => 'Thank you for your patience. Our team will look into this personally and reply to you right here.',
            'hi' => 'आपके धैर्य के लिए धन्यवाद। हमारी टीम खुद इसे देखेगी और यहीं आपको जवाब देगी।',
            'hi-Latn' => 'Aap thoda patience rakhiye, hamari team khud aapki baat dekh rahi hai aur yahin aapko reply karegi.',
        ],
        'assigned' => [
            'en' => 'Your request has been assigned to our support team.',
            'hi' => 'आपका अनुरोध हमारी सपोर्ट टीम को असाइन कर दिया गया है।',
            'hi-Latn' => 'Aapki request support team ko assign kar di gayi hai.',
        ],
        'ticket_registered' => [
            'en' => "Thank you for waiting. Your support request has been registered successfully.\n\nTicket ID: #{ref}\n\nOur team will review your request and reply here. You can also return using your registered email and Support PIN.\n\nYou may check your ticket status again in 2–24 hours.",
            'hi' => "प्रतीक्षा के लिए धन्यवाद। आपका सपोर्ट अनुरोध सफलतापूर्वक दर्ज कर लिया गया है।\n\nटिकट ID: #{ref}\n\nहमारी टीम आपके अनुरोध की समीक्षा करके यहीं जवाब देगी। आप अपने रजिस्टर्ड ईमेल और सपोर्ट पिन से भी वापस आ सकते हैं।\n\nआप 2–24 घंटे में अपने टिकट की स्थिति फिर से देख सकते हैं।",
            'hi-Latn' => "Wait karne ke liye dhanyavaad. Aapki support request successfully register ho gayi hai.\n\nTicket ID: #{ref}\n\nHamari team aapki request review karke yahin reply karegi. Aap apne registered email aur Support PIN se bhi wapas aa sakte hain.\n\nAap 2–24 ghante mein apne ticket ka status dobara check kar sakte hain.",
        ],
        'ticket_registered_guest' => [
            'en' => "Thank you for waiting. Your support request has been registered successfully.\n\nTicket ID: #{ref}\n\nOur team will review your request and reply here.\n\nYou may check back on your ticket in 2–24 hours.",
            'hi' => "प्रतीक्षा के लिए धन्यवाद। आपका सपोर्ट अनुरोध सफलतापूर्वक दर्ज कर लिया गया है।\n\nटिकट ID: #{ref}\n\nहमारी टीम आपके अनुरोध की समीक्षा करके यहीं जवाब देगी।\n\nआप 2–24 घंटे में फिर से देख सकते हैं।",
            'hi-Latn' => "Wait karne ke liye dhanyavaad. Aapki support request successfully register ho gayi hai.\n\nTicket ID: #{ref}\n\nHamari team aapki request review karke yahin reply karegi.\n\nAap 2–24 ghante mein dobara check kar sakte hain.",
        ],
        'ticket_existing' => [
            'en' => 'Your request is already with our team as ticket {ref}. They will reply in this chat.',
            'hi' => 'आपका अनुरोध पहले से टिकट {ref} के रूप में हमारी टीम के पास है। वे इसी चैट में जवाब देंगे।',
            'hi-Latn' => 'Aapki request pehle se ticket {ref} ke roop mein team ke paas hai. Woh isi chat mein reply karenge.',
        ],
        'ticket_failed' => [
            'en' => "Sorry — could not create a ticket right now. Please leave your message and email here.",
            'hi' => 'क्षमा करें — अभी टिकट नहीं बन पाया। कृपया अपना मैसेज और ईमेल यहाँ छोड़ दें।',
            'hi-Latn' => 'Sorry — abhi ticket create nahi ho paaya. Please apna message aur email yahan chhod dein.',
        ],
        'restricted' => [
            'en' => "I can't process {action} directly in chat — our support team will assist you.",
            'hi' => "मैं चैट में सीधे {action} प्रोसेस नहीं कर सकता — हमारी सपोर्ट टीम आपकी सहायता करेगी।",
            'hi-Latn' => "Main chat mein directly {action} process nahi kar sakta — hamari support team aapki help karegi.",
        ],
        'clarify' => [
            'en' => 'Could you share a bit more detail — for example the domain or service involved and what you see (error message, step where it fails)?',
            'hi' => 'कृपया थोड़ा और विवरण दें — जैसे कौन सा डोमेन या सर्विस है और आपको क्या दिख रहा है (एरर मैसेज, किस स्टेप पर दिक्कत आती है)?',
            'hi-Latn' => 'Thoda aur detail share kariye — jaise kaunsa domain ya service hai aur aapko kya dikh raha hai (error message, kis step par problem aati hai)?',
        ],
        'clarify_sales' => [
            'en' => 'Happy to help. Which service or plan would you like to know about?',
            'hi' => 'ज़रूर, मदद करूँगा। आप किस सर्विस या प्लान के बारे में जानना चाहते हैं?',
            'hi-Latn' => 'Zaroor, main help karunga. Aap kis service ya plan ke baare mein jaanna chahte hain?',
        ],
        'after_hours' => [
            'en' => 'Our team works {hours} IST every day; they will reply from {next}.',
            'hi' => 'हमारी टीम हर दिन {hours} IST काम करती है; वे {next} से जवाब देंगे।',
            'hi-Latn' => 'Hamari team roz {hours} IST kaam karti hai; woh {next} se reply karenge.',
        ],
        'faq_footer' => [
            'en' => '',
            'hi' => '',
            'hi-Latn' => '',
        ],
        'language_switched' => [
            'en' => "Sure! I'll reply in English from now on. How can I help you today?",
            'hi' => 'जी बिल्कुल! अब से मैं हिंदी में जवाब दूँगा। आज मैं आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Bilkul! Ab se main Hinglish mein reply karunga. Aaj main aapki kaise madad kar sakta hoon?',
        ],
        'language_switched_other' => [
            'en' => "Sure! Feel free to write your question in {language} and I'll do my best to reply in {language}. How can I help you today?",
            'hi' => 'जी बिल्कुल! आप अपना सवाल {language} में लिख सकते हैं, मैं उसी भाषा में जवाब देने की कोशिश करूँगा। आज मैं आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Bilkul! Aap apna sawaal {language} mein likh sakte hain, main usi language mein reply karne ki koshish karunga. Aaj main aapki kaise madad kar sakta hoon?',
        ],
        'polite_boundary' => [
            'en' => "I understand you may be frustrated, and I'm here to help. Please keep our conversation respectful and let me know how I can assist you with {brand}'s services.",
            'hi' => 'मैं समझ सकता हूँ कि आप परेशान हो सकते हैं, और मैं आपकी मदद करने के लिए यहाँ हूँ। कृपया सम्मानजनक भाषा में बात करें और बताएं कि मैं {brand} की सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Main samajh sakta hoon ki aap pareshan ho sakte hain, aur main aapki madad karne ke liye yahan hoon. Please respectful language mein baat karein aur batayein ki main {brand} ki services mein aapki kaise madad kar sakta hoon?',
        ],
        'polite_boundary_firm' => [
            'en' => "I truly want to help you, but I can only assist when the conversation stays respectful. Whenever you're ready to share your question about {brand}, I'll be glad to help.",
            'hi' => 'मैं सच में आपकी मदद करना चाहता हूँ, लेकिन बातचीत सम्मानजनक रहने पर ही मैं सहायता कर पाऊँगा। जब भी आप {brand} से जुड़ा अपना सवाल साझा करना चाहें, मुझे मदद करके खुशी होगी।',
            'hi-Latn' => 'Main sach mein aapki madad karna chahta hoon, lekin baat respectful rehne par hi main help kar paunga. Jab bhi aap {brand} se juda apna sawaal share karna chahein, mujhe madad karke khushi hogi.',
        ],
        'clarify_polite' => [
            'en' => "I didn't quite catch that. Could you please let me know how I can help you with {brand}'s services?",
            'hi' => 'मुझे आपकी बात ठीक से समझ नहीं आई। कृपया बताएं कि मैं {brand} की सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Mujhe aapki baat theek se samajh nahi aayi. Please batayein ki main {brand} ki services mein aapki kaise madad kar sakta hoon?',
        ],
        'assistant_resumed' => [
            'en' => "I'm here to help! How can I assist you with {brand}'s services today?",
            'hi' => 'मैं यहाँ आपकी मदद के लिए हूँ! बताइए, मैं {brand} की सेवाओं में आपकी कैसे मदद कर सकता हूँ?',
            'hi-Latn' => 'Main yahan aapki madad ke liye hoon! Batayein, main {brand} ki services mein aapki kaise help kar sakta hoon?',
        ],
        'agent_busy_wait' => [
            'en' => 'Our support team has received your messages and will reply shortly.',
            'hi' => 'हमारी सपोर्ट टीम को आपके संदेश मिल गए हैं और वे जल्द ही जवाब देंगे।',
            'hi-Latn' => 'Hamari support team ko aapke messages mil gaye hain aur woh jald hi reply karenge.',
        ],
    ];

    /**
     * Handle a new customer message. Returns the bot Message created synchronously (or null when
     * the AI step was deferred / a human handles the chat).
     */
    public static function handle(Conversation $conversation, Message $message): ?Message
    {
        $conversation->refresh()->loadMissing('property.tenant');
        $text = (string) $message->content;
        // Tracked even while a person handles the chat: the ticket confirmation that may follow uses it.
        $lang = self::updateLanguage($conversation, $text);
        if ($conversation->handler === 'human' && ! self::resumeWhileTicketWaits($conversation)) {
            self::notifyIfAgentSilent($conversation, $lang);

            return null;
        }

        if (self::asksWhoCreated($text)) {
            return self::botReply($conversation, self::t('creator', $lang, self::identityVars($conversation->property)), ['source' => 'identity']);
        }
        if (self::asksIfAutomated($text)) {
            return self::botReply($conversation, self::t('identity', $lang, self::identityVars($conversation->property)), ['source' => 'identity']);
        }

        // Pure language-switch requests ("talk in english", "hindi mein baat karo") switch cleanly without escalating.
        if (SearchText::isLanguageSwitchOnly($text)) {
            $other = SearchText::requestedOtherLanguage($text);
            if ($other !== null && SearchText::requestedLanguage($text) === null) {
                return self::botReply($conversation, self::t('language_switched_other', $lang, ['language' => $other]), ['source' => 'language_switch', 'language' => $other]);
            }

            return self::botReply($conversation, self::t('language_switched', $lang), ['source' => 'language_switch', 'language' => $lang]);
        }

        // "Explain that in Hindi" / "translate this to English": let AI re-explain the last answer if enabled and available.
        if (SearchText::asksToTranslatePrevious($text)) {
            $settings = AiSetting::forTenant($conversation->property->tenant_id);
            $hasSubstantive = Message::where('conversation_id', $conversation->id)
                ->where('sender_type', 'bot')
                ->whereIn('metadata->source', ['faq', 'ai', 'ai_clarify'])
                ->exists();
            if ($hasSubstantive && AiBudgetService::blockReason($settings, $conversation->visitor_id) === null) {
                return self::deferToAi($conversation, $message);
            }

            return self::botReply($conversation, self::t('language_switched', $lang), ['source' => 'language_switch', 'language' => $lang]);
        }

        // Thanks / goodbye / "how are you": a short friendly answer, no AI cost, never an escalation.
        if ($small = self::smallTalk($text)) {
            return self::botReply($conversation, self::t($small, $lang), ['source' => 'small_talk']);
        }
        // A bare "ok" / "got it" needs no reply, unless it answers a question the assistant just asked.
        if (self::isAcknowledgement($text) && ! self::lastBotAskedQuestion($conversation)) {
            return null;
        }

        // A plain "hello" never needs the paid AI: the opening greeting already welcomed a first-time visitor; a later one
        // gets one short friendly line. (This also means a provider outage can never turn "hello" into an escalation.)
        if (self::isHello($text)) {
            $said = Message::where('conversation_id', $conversation->id)->where('sender_type', 'visitor')->count();

            return $said <= 1 ? null : self::botReply($conversation, self::t('hello_again', $lang), ['source' => 'small_talk']);
        }

        // Profanity / abuse / rude messages: de-escalate calmly like professional support unless a concrete issue also needs handling.
        if (self::isAbusiveOrRude($text)) {
            $hasIssue = self::restrictedAction($text) !== null
                || self::wantsHuman($text)
                || ServiceScope::hasConcreteIssue($text);
            if (! $hasIssue) {
                $prior = Message::where('conversation_id', $conversation->id)
                    ->where('sender_type', 'bot')
                    ->where('metadata->source', 'polite_boundary')
                    ->count();
                $key = $prior >= 2 ? 'polite_boundary_firm' : 'polite_boundary';

                return self::botReply($conversation, self::t($key, $lang, ['brand' => self::brand($conversation->property)]), ['source' => 'polite_boundary']);
            }
        }

        // Pure gibberish / keyboard mashing / nonsense punctuation: ask politely instead of wasting AI or escalating.
        if (self::isGibberishOrNonsense($text) && ! self::lastBotAskedQuestion($conversation)) {
            return self::botReply($conversation, self::t('clarify_polite', $lang, ['brand' => self::brand($conversation->property)]), ['source' => 'clarify']);
        }

        // A long back-and-forth with the assistant: the team takes it from here, so the customer is never stuck in a loop.
        if (self::reachedMessageLimit($conversation)) {
            $reply = self::transferSupportTeam($conversation, $message, $lang, 'message_limit', self::t('patience', $lang));
            // While the ticket waits the assistant had been answering; after this note it stays quiet until the team replies.
            Conversation::whereKey($conversation->id)->where('handler', 'ai')->update(['handler' => 'human', 'ai_pending_since' => null]);
            $conversation->handler = 'human';

            return $reply;
        }

        // "customer care number", "kisi se phone pe baat karni hai": they asked HOW to reach us, so the number is the answer.
        if (preg_match('/\b(number|nambar|no|phone|mobile|call|whats\s*app?|helpline|customer\s+care)\b|नंबर|फोन|फ़ोन/iu', $text)
            && ($contact = self::faqMatch($conversation->property, $text)) && preg_match('/\b(contact|phone)\b/i', $contact->question)) {
            return self::botReply($conversation, $contact->answer, ['source' => 'faq', 'faq_id' => $contact->id]);
        }

        if (self::wantsHuman($text)) {
            return self::transferSupportTeam($conversation, $message, $lang, 'customer_request');
        }

        // "refund milega kya?", "is there a money back guarantee?" ask about the POLICY: answered from the approved FAQ.
        // "mujhe refund chahiye" asks for an action and still goes to the team.
        if (preg_match('/\b(policy|guarantee|milega\s+kya|milta\s+hai|mil\s+sakta|kitne\s+din|is\s+there|do\s+you|can\s+i\s+get|eligible)\b|नीति|मिलेगा/iu', $text)
            && preg_match('/\b(refund|money\s*back|paisa\s+wapa?s|paise\s+wapa?s)\b|रिफंड|पैसा\s+वापस/iu', $text)
            && ($policy = self::faqMatch($conversation->property, $text)) && preg_match('/refund|money.?back/i', $policy->question)) {
            return self::botReply($conversation, $policy->answer, ['source' => 'faq', 'faq_id' => $policy->id]);
        }

        if ($restricted = self::restrictedAction($text)) {
            $prefix = self::t('restricted', $lang, ['action' => $restricted[1]]);
            return self::transferSupportTeam($conversation, $message, $lang, 'restricted_action', $prefix, $restricted[0]);
        }

        // Clearly off-topic questions ("bitcoin price today", "who is the prime minister", "cricket match") go to the team before FAQ scoring.
        if (! self::isGreetingOnly($text) && ServiceScope::isOffTopic($text, $conversation->property)) {
            return self::transferSupportTeam($conversation, $message, $lang, 'out_of_scope');
        }

        $settings = AiSetting::forTenant($conversation->property->tenant_id);
        $block = false; // not checked yet (the check may record a budget alert, so it runs only when needed)

        if ($faq = self::faqMatch($conversation->property, $text)) {
            $naturalAi = (bool) (($conversation->property?->tenant?->settings ?? [])['natural_ai_replies'] ?? false);
            // When natural AI replies are active (or when a non-English customer asks an English FAQ), let AI phrase a
            // tailored, natural answer from approved knowledge; otherwise return the curated FAQ directly at zero AI cost.
            if (($naturalAi || ($lang !== 'en' && SearchText::language((string) $faq->answer) !== $lang))
                && ($block = AiBudgetService::blockReason($settings, $conversation->visitor_id)) === null) {
                return self::deferToAi($conversation, $message);
            }

            return self::botReply($conversation, $faq->answer . self::t('faq_footer', $lang), ['source' => 'faq', 'faq_id' => $faq->id]);
        }

        if ($block === false) {
            $block = AiBudgetService::blockReason($settings, $conversation->visitor_id);
        }
        if ($block === null) {
            return self::deferToAi($conversation, $message);
        }

        // No AI available (disabled, budget reached, visitor limit): FAQ-only + human fallback.
        if (count(SearchText::terms($text)) <= 3 && $conversation->clarifications_asked < 1 && ! self::isGreetingOnly($text)) {
            $conversation->increment('clarifications_asked');

            $isProblem = (bool) preg_match('/\b(error|failed?|not\s+(working|opening|loading)|issue|problem|dikk?at|kharab|down|bug|403|500|slow|cannot|cant|ka?am\s+(nahi|nahin|nhi)\s+(kar|kr)\w*|(nahi|nahin|nhi)\s+(chal|khul|aa|ho|mil|kar|kr|load|open|work)\w*|(chal|khul|open|load|work|aa|send|login)\s+(nahi|nahin|nhi)\w*|band\s+(hai|ho\s+gaya)|ruk\s+gaya|atak\s+gaya)\b/i', $text);
            $clarifyKey = $isProblem ? 'clarify' : 'clarify_sales';

            return self::botReply($conversation, self::t($clarifyKey, $lang), ['source' => 'clarify']);
        }
        if (self::isGreetingOnly($text)) {
            return null; // the opening greeting already answered
        }

        return self::transferSeniorDepartment($conversation, $message, $lang, 'ai_escalation');
    }

    /**
     * Reply to a waiting customer message right after staff hands the chat back to the assistant.
     * Never escalates back to human so handler remains 'ai'.
     */
    public static function handleAfterResume(Conversation $conversation, Message $message): ?Message
    {
        $conversation->refresh()->loadMissing('property.tenant');
        if ($conversation->handler !== 'ai') {
            return null;
        }

        $text = (string) $message->content;
        $lang = self::updateLanguage($conversation, $text);

        if (self::asksWhoCreated($text)) {
            return self::botReply($conversation, self::t('creator', $lang, self::identityVars($conversation->property)), ['source' => 'identity']);
        }
        if (self::asksIfAutomated($text)) {
            return self::botReply($conversation, self::t('identity', $lang, self::identityVars($conversation->property)), ['source' => 'identity']);
        }
        if (SearchText::isLanguageSwitchOnly($text)) {
            $other = SearchText::requestedOtherLanguage($text);
            if ($other !== null && SearchText::requestedLanguage($text) === null) {
                return self::botReply($conversation, self::t('language_switched_other', $lang, ['language' => $other]), ['source' => 'language_switch', 'language' => $other]);
            }

            return self::botReply($conversation, self::t('language_switched', $lang), ['source' => 'language_switch', 'language' => $lang]);
        }
        if ($small = self::smallTalk($text)) {
            return self::botReply($conversation, self::t($small, $lang), ['source' => 'small_talk']);
        }
        if (self::isHello($text)) {
            return self::botReply($conversation, self::t('hello_again', $lang), ['source' => 'small_talk']);
        }
        if (self::isAbusiveOrRude($text)) {
            return self::botReply($conversation, self::t('polite_boundary', $lang, ['brand' => self::brand($conversation->property)]), ['source' => 'polite_boundary']);
        }

        $settings = AiSetting::forTenant($conversation->property->tenant_id);
        if ($faq = self::faqMatch($conversation->property, $text)) {
            $naturalAi = (bool) (($conversation->property?->tenant?->settings ?? [])['natural_ai_replies'] ?? false);
            if (($naturalAi || ($lang !== 'en' && SearchText::language((string) $faq->answer) !== $lang))
                && AiBudgetService::blockReason($settings, $conversation->visitor_id) === null) {
                return self::deferToAi($conversation, $message);
            }

            return self::botReply($conversation, $faq->answer . self::t('faq_footer', $lang), ['source' => 'faq', 'faq_id' => $faq->id]);
        }

        if (AiBudgetService::blockReason($settings, $conversation->visitor_id) === null) {
            return self::deferToAi($conversation, $message);
        }

        return self::botReply($conversation, self::t('assistant_resumed', $lang, ['brand' => self::brand($conversation->property)]), ['source' => 'assistant_resumed']);
    }

    /** If a human replied once and the customer sends 3+ unanswered messages, post one polite wait notice. */
    private static function notifyIfAgentSilent(Conversation $conversation, string $lang): void
    {
        if ($conversation->support_state !== ConversationStateMachine::AGENT_ACTIVE || $conversation->status === 'closed') {
            return;
        }
        $lastAgent = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'agent')
            ->where('visibility', 'public')
            ->orderByDesc('seq')
            ->first();
        if (! $lastAgent) {
            return;
        }
        $alreadyNotified = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'system')
            ->where('seq', '>', $lastAgent->seq)
            ->where('metadata->event', 'agent_busy_wait')
            ->exists();
        if ($alreadyNotified) {
            return;
        }
        $unanswered = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'visitor')
            ->where('seq', '>', $lastAgent->seq)
            ->count();
        if ($unanswered >= 3) {
            Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => 'system',
                'message_type' => 'text',
                'is_automated' => true,
                'content' => self::t('agent_busy_wait', $lang),
                'metadata' => ['event' => 'agent_busy_wait'],
                'is_read' => true,
            ]);
        }
    }

    /**
     * After the 60-second window ended in a ticket and NOBODY from the team has joined yet, the customer is not left in
     * silence: the assistant keeps answering their questions while the ticket waits. The moment a team member takes
     * over or replies, `handler` becomes "human" again (ConversationService) and the assistant stops.
     */
    private static function resumeWhileTicketWaits(Conversation $conversation): bool
    {
        return DB::transaction(function () use ($conversation) {
            $c = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
            if (! $c || $c->handler !== 'human' || $c->status === 'closed' || $c->handover_by) {
                return false;
            }
            if (in_array($c->support_state, [ConversationStateMachine::AGENT_ASSIGNED, ConversationStateMachine::AGENT_ACTIVE, ConversationStateMachine::WAITING_FOR_CUSTOMER], true)) {
                return false;
            }
            if (\App\Models\Escalation::where('conversation_id', $c->id)->where('status', 'waiting')->exists()) {
                return false; // the team is being called right now
            }
            if (! \App\Models\Ticket::where('open_conversation_id', $c->id)->exists()) {
                return false;
            }
            if (Message::where('conversation_id', $c->id)->where('sender_type', 'agent')->exists()) {
                return false; // a person already talked here
            }
            if (\App\Models\Escalation::where('conversation_id', $c->id)->where('reason', 'message_limit')->exists()
                || Message::where('conversation_id', $c->id)->where('sender_type', 'bot')->where('metadata->reason', 'message_limit')->exists()) {
                return false; // the customer was told the team will reply: the assistant does not jump back in
            }
            $c->forceFill(['handler' => 'ai'])->save();
            $conversation->handler = 'ai';

            return true;
        });
    }

    /** Let the assistant answer after the HTTP response (cron `chatbox:process-ai` picks up anything left pending). */
    private static function deferToAi(Conversation $conversation, Message $message): ?Message
    {
        $conversation->forceFill(['ai_pending_since' => now()])->save();
        $convId = $conversation->id;
        $msgId = $message->id;
        if (app()->runningInConsole()) {
            app(AiResponder::class)->run($convId, $msgId);
        } else {
            dispatch(fn () => app(AiResponder::class)->run($convId, $msgId))->afterResponse();
        }

        return null;
    }

    /** Hand over to staff: routes through transferSupportTeam for the 1-minute live wait window. */
    public static function requestHuman(Conversation $conversation, Message $message, string $lang, string $reason, string $prefix = ''): ?Message
    {
        return self::transferSupportTeam($conversation, $message, $lang, $reason, $prefix);
    }

    /**
     * Start the senior-support process (the real 60-second window). Staff-only requests keep their category and
     * summary for the ticket that follows if nobody joins. Duplicate triggers return the running escalation.
     */
    public static function transferSupportTeam(Conversation $conversation, Message $message, string $lang, string $source, string $prefix = '', string $category = 'general', ?array $summary = null): ?Message
    {
        try {
            $r = EscalationService::request($conversation, $source, array_filter([
                'category' => $category !== 'general' ? $category : null,
                'summary' => $summary,
                'source' => $source,
                'prefix' => $prefix,
            ], fn ($v) => $v !== null && $v !== ''), $lang);
        } catch (\Throwable $e) {
            Log::error('Escalation failed: ' . $e->getMessage(), ['conversation' => $conversation->id]);

            return self::botReply($conversation, $prefix . self::t('ticket_failed', $lang), ['source' => 'escalation_failed'], true);
        }

        // The chat already has an open ticket (the assistant kept helping while it waits): say so instead of staying silent.
        if (! $r['created'] && ! $r['escalation'] && $r['ticket']) {
            $text = ($prefix !== '' ? $prefix . "\n\n" : '') . self::t('ticket_existing', $lang, ['ref' => $r['ticket']->reference]);

            return self::botReply($conversation, $text, ['source' => 'ticket_existing', 'ticket_id' => $r['ticket']->id, 'reason' => $source], true);
        }

        return Message::where('conversation_id', $conversation->id)->where('sender_type', 'bot')->orderByDesc('seq')->first();
    }

    /** Customer messages the assistant may answer in one stretch before the team takes over ("10–15 messages"). */
    public const MESSAGE_LIMIT = 12;

    /**
     * Counts the customer's messages since the team was last involved (a staff reply, a handover or a ticket notice),
     * so each stretch of assistant-only chat gets at most one patience note.
     */
    private static function reachedMessageLimit(Conversation $conversation): bool
    {
        $boundary = (int) Message::where('conversation_id', $conversation->id)
            ->where(function ($q) {
                $q->where('sender_type', 'agent')
                    ->orWhere(fn ($b) => $b->where('sender_type', 'bot')->where(fn ($s) => $s
                        ->where('metadata->source', 'handover')->orWhere('metadata->source', 'ticket')->orWhere('metadata->source', 'ticket_existing')));
            })
            ->max('seq');

        return Message::where('conversation_id', $conversation->id)->where('sender_type', 'visitor')->where('seq', '>', $boundary)->count() >= self::MESSAGE_LIMIT;
    }
    public static function transferSeniorDepartment(Conversation $conversation, Message $message, string $lang, string $source, string $prefix = '', string $category = 'general', ?array $summary = null): ?Message
    {
        return self::transferSupportTeam($conversation, $message, $lang, $source, $prefix, $category, $summary);
    }

    /** Escalate with a ticket (summary optional, e.g. from the LLM). */
    public static function escalate(Conversation $conversation, Message $message, string $lang, string $source, string $prefix = '', string $category = 'general', ?array $summary = null): ?Message
    {
        try {
            [$ticket, $created] = TicketService::createOrReuse($conversation, array_filter([
                'source' => $source,
                'category' => $category,
                'summary' => $summary,
                'idempotency_key' => 'msg-' . $message->id,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::error('Ticket creation failed: ' . $e->getMessage(), ['conversation' => $conversation->id]);

            return self::botReply($conversation, $prefix . self::t('ticket_failed', $lang), ['source' => 'escalation_failed'], true);
        }

        return self::botReply($conversation, $prefix . self::t($created ? 'ticket_registered' : 'ticket_existing', $lang, ['ref' => $ticket->reference]) . self::hoursNote($conversation->property, $lang), ['source' => 'ticket', 'ticket_id' => $ticket->id], true);
    }

    /**
     * Save a bot message only if the AI still owns the conversation (row lock). $afterHandover
     * allows the single escalation notice that is sent at the moment of handing over.
     */
    public static function botReply(Conversation $conversation, string $content, array $meta = [], bool $afterHandover = false): ?Message
    {
        return DB::transaction(function () use ($conversation, $content, $meta, $afterHandover) {
            $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
            if (! $locked || ($locked->handler === 'human' && ! $afterHandover)) {
                return null;
            }

            return Message::create([
                'conversation_id' => $conversation->id,
                'sender_type' => 'bot',
                'message_type' => 'text',
                'content' => $content,
                'is_automated' => in_array($meta['source'] ?? '', ['handover', 'ticket', 'escalation_failed'], true),
                'metadata' => $meta,
                'is_read' => true,
            ]);
        });
    }

    /** @return string|null template key for pure pleasantries (thanks, goodbye, how are you) */
    public static function smallTalk(string $text): ?string
    {
        $t = trim($text);
        // "thanks bhai", "ok thank you sir", "thank u ji": a polite word around the thanks is still just thanks.
        $polite = '(\s+(bhai|bhaiya|sir|ji|bro|dost|yaar|madam|ma\'?am|team|a\s+lot|so\s+much|जी|भाई|सर))*';
        if (preg_match('/^\s*((ok|okay|achha|accha)\s+)?(thanks|thank\s*(you|u)(\s+(so|very)\s+much)?|thnx|thx|ty|dhanyavaa?d|dhanyawad|shukriya|धन्यवाद|शुक्रिया)' . $polite . '[\s!.,]*$/iu', $t)) {
            return 'thanks';
        }
        if (preg_match('/^\s*(bye(\s+bye)?|goodbye|good\s*night|see\s+you(\s+later)?|alvida|tata|ok\s+bye|thanks?\s+bye)[\s!.,]*$/iu', $t)) {
            return 'bye';
        }
        if (preg_match('/^\s*(how\s+are\s+(you|u)|how\s+r\s+u|kaise\s+ho|kaisi\s+ho|aap\s+kaise\s+ho)[\s?!.,]*$/iu', $t)) {
            return 'how_are_you';
        }

        return null;
    }

    public static function isHello(string $text): bool
    {
        return (bool) preg_match('/^\s*(hi+|hello+|hey+|hii+|namaste|namaskar|good\s+(morning|afternoon|evening)|नमस्ते)[\s!.,]*$/iu', $text);
    }

    public static function isAcknowledgement(string $text): bool
    {
        return (bool) preg_match('/^\s*(ok|okay|k|alright|got\s+it|cool|great|fine|accha|achha|theek\s+hai|thik\s+hai|samajh\s+gaya|hmm+)[\s!.,]*$/iu', $text);
    }

    /** Profanity, insults, or abusive language (EN, Roman Hinglish, Hindi Devanagari). */
    public static function isAbusiveOrRude(string $text): bool
    {
        return (bool) preg_match(
            '/\b(fuck\w*|f\*+k|shit\w*|bitch\w*|bastard\w*|asshole\w*|dickhead|dumbass|motherfuck\w*|bullshit|stupid|idiot|moron|useless|pathetic|trash|garbage|scam\w*|fraud\w*|cheat\w*|shut\s+up|go\s+to\s+hell|wtf|stfu|bloody\s+hell|worst\s+(service|company|hosting|support))\b'
            . '|\b(madarchod\w*|maderchod\w*|bhenchod\w*|behenchod\w*|bhosd\w*|bsdk|chutiya\w*|chutiye|gandu\w*|gaandu\w*|harami\w*|haramkhor\w*|kamina\w*|kameena\w*|kamine|kutta|kutti|saala|saale|laund\w*|lund|randi|suar|gadha|pagal|bewakoof|ullu|ghatiya|bakwas|bakwaas|bekar|bekaar|chor\s+company|farzi|dhoka|dhokha|thug|mc|bc)\b/iu',
            $text
        ) || (bool) preg_match('/(मादरचोद|बहनचोद|भोसड़ी|चूतिया|गांडू|हरामी|कमीना|कमीने|बकवास|घटिया|बेकार|फर्जी|धोखा|बेवकूफ|पागल|कुत्ता)/u', $text);
    }

    /** Keyboard mashing, pure symbols, repeated characters, or pure filler laughter. */
    public static function isGibberishOrNonsense(string $text): bool
    {
        $t = trim($text);
        if ($t === '' || self::isHello($t) || self::smallTalk($t) !== null || self::isAcknowledgement($t)) {
            return false;
        }
        if (ServiceScope::looksServiceRelated($t, null)) {
            return false;
        }
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}|\b[a-z0-9-]+\.(com|in|net|org|io|co|xyz|shop|site|online)\b/i', $t)) {
            return false;
        }
        if (! preg_match('/[\p{L}\p{N}]/u', $t)) {
            return true; // pure punctuation / symbols / emojis
        }
        if (preg_match('/^\s*(?:(?:asdf\w*|qwer\w*|zxcv\w*|hjkl\w*|jkl\w*|fghj\w*|dfgh\w*|ha(?:ha)+|he(?:he)+|hi(?:hi)+|lol+|lmao+|rofl+|blah|hmm+|zzz+)\s*)+[\s!?.]*$/iu', $t)) {
            return true;
        }
        if (preg_match('/^(.)\1{4,}$/u', preg_replace('/\s+/u', '', $t) ?? $t)) {
            return true;
        }
        $words = preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 2) {
            $allConsonantMash = true;
            foreach ($words as $w) {
                if (! preg_match('/^[bcdfghjklmnpqrstvwxz]{5,}$/i', $w)) {
                    $allConsonantMash = false;
                    break;
                }
            }
            if ($allConsonantMash) {
                return true;
            }
        }

        return false;
    }

    /** True when the assistant's last message was a clarifying question (so a bare "ok" is an answer, not small talk). */
    private static function lastBotAskedQuestion(Conversation $conversation): bool
    {
        $last = Message::where('conversation_id', $conversation->id)->where('sender_type', 'bot')->orderByDesc('seq')->first();

        return $last && in_array($last->metadata['source'] ?? '', ['clarify', 'ai_clarify', 'clarify_sales'], true);
    }

    /** Customer asks whether they are talking to a bot / AI / person (not asking to be connected). */
    public static function asksIfAutomated(string $text): bool
    {
        if (preg_match('/\b(talk|speak|connect|transfer|baat\s+kar(a|ao|va)|want|need|chahiye|chahta|chahti)\b/iu', $text)) {
            return false; // an actual request for a person goes to the escalation flow
        }

        return (bool) preg_match('/\b(are|r)\s+(you|u)\s+(a\s+|an\s+)?(real\s+)?(bot|robot|chat\s*bot|ai|automated|machine|human|person|real|live|agent)\b'
            . '|\b(is\s+this|this\s+is)\s+(a\s+|an\s+)?(bot|robot|ai|automated|human|real\s+person|auto\s*reply)\b'
            . '|\b(kya|kyaa)\s+(aap|ap|tum|tm|ye|yeh|this)\b.{0,25}\b(bot|robot|ai|human|insaan|insan|real|automatic|auto)\b'
            . '|\b(aap|ap|tum|tm|ye|yeh)\s+(bot|robot|ai|insaan|insan|human)\s*(ho|hai|hain|h)?\b'
            . '|\b(bot|robot|ai)\s+(ho|hai|hain|h)\b/iu', $text)
            || (bool) preg_match('/(क्या\s+(आप|यह|ये).{0,20}(बॉट|रोबोट|इंसान|एआई|ऑटोमैटिक))|((बॉट|रोबोट)\s+(हो|है|हैं))/u', $text);
    }

    /** Customer asks who made/created/trained the assistant or which AI model it uses. */
    public static function asksWhoCreated(string $text): bool
    {
        return (bool) preg_match(
            '/\b(who|which\s+company)\s+(made|created|built|developed|designed|trained|owns?|programmed)\s+(you|u|this\s+(chat|assistant|bot))\b'
            . '|\b(what|which)\s+(ai\s+)?(model|llm|system)\s+(are\s+(you|u)|do\s+(you|u)\s+use)\b'
            . '|\b(are|r)\s+(you|u)\s+(chat\s*gpt|gpt[-\s]?\d*|gemini|claude|openai|anthropic|deepseek|llama)\b'
            . '|\bwho\s+powered\s+(you|u)\b'
            . '|\b(tumhe|tmhe|tujhe|aapko|apko|tumko)\s+(kisne|kaun|kon|kis\s+company\s+ne)\s+banay\w*\b'
            . '|\b(kisne|kaun|kon)\s+banay\w*\s+(tumhe|tmhe|tujhe|aapko|hai\s+tumhe|hai\s+aapko)\b'
            . '|\b(tumhara|aapka)\s+(creator|developer|maker)\s+(kaun|kon)\b/iu',
            $text
        ) || (bool) preg_match('/(तुम्हें|आपको|तुमको).{0,15}(किसने|कौन).{0,15}बनाया|(किसने|कौन)\s+बनाया/u', $text);
    }

    /** Optional custom assistant name set per website in widget settings. */
    public static function assistantName(?Property $property): ?string
    {
        $name = trim((string) ($property?->widget_config['assistant_name'] ?? ''));

        return $name !== '' ? $name : null;
    }

    /** @return array{brand: string, intro: string, intro_hi: string, intro_hinglish: string} */
    public static function identityVars(?Property $property): array
    {
        $brand = self::brand($property);
        $name = self::assistantName($property);

        return [
            'brand' => $brand,
            'intro' => $name ? "{$name}, a support assistant" : 'a support assistant',
            'intro_hi' => $name ? "{$name} (सपोर्ट असिस्टेंट)" : 'सपोर्ट असिस्टेंट',
            'intro_hinglish' => $name ? "{$name} (support assistant)" : 'support assistant',
        ];
    }

    /**
     * Customer-facing company name, the same everywhere (greeting, staff label, assistant): the brand an admin set in
     * the widget settings, else the REGISTERED COMPANY name ("SaluteHost"), else the website name. A website called
     * "SaluteHost Web Portal" therefore greets as "SaluteHost Support", not "SaluteHost Web Portal Support".
     */
    public static function brand(?Property $property): string
    {
        $configured = trim((string) ($property?->widget_config['brand_name'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }
        $company = trim((string) ($property?->tenant?->name ?? ''));
        if ($company !== '') {
            return $company;
        }
        $site = trim((string) ($property?->site_name ?? ''));

        return $site !== '' ? $site : 'our';
    }
    public static function wantsHuman(string $text): bool
    {
        foreach (self::HUMAN_PATTERNS as $p) {
            if (preg_match($p, $text)) {
                return true;
            }
        }

        return in_array(mb_strtolower(trim($text, " .!?\t\n")), ['agent', 'human', 'talk to agent', 'live agent', 'support'], true);
    }

    /** @return array{0: string, 1: string}|null [ticket category, action label] for action REQUESTS (not how-to questions) */
    public static function restrictedAction(string $text): ?array
    {
        $t = mb_strtolower($text);
        if (preg_match('/\b(how|kaise|kya|steps?|guide|process|kitna|price|cost)\b|\?\s*$|कैसे/u', $t) && ! preg_match('/\b(refund)\b/', $t)) {
            return null; // informational question: answer from knowledge instead
        }
        foreach (self::RESTRICTED as [$pattern, $category, $label]) {
            if (preg_match($pattern, $t)) {
                return [$category, $label];
            }
        }

        return null;
    }

    public static function t(string $key, string $lang, array $vars = []): string
    {
        $s = self::T[$key][$lang] ?? self::T[$key]['en'];
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }

        return $s;
    }

    public static function hoursNote(?Property $property, string $lang): string
    {
        if (BusinessHours::isOpen($property)) {
            return '';
        }
        $cfg = BusinessHours::config($property);
        $next = BusinessHours::nextOpening($property);

        return ' ' . self::t('after_hours', $lang, [
            'hours' => "{$cfg['start']}–{$cfg['end']}",
            'next' => $next->format('D, d M h:i A'),
        ]);
    }

    private static function updateLanguage(Conversation $conversation, string $text): string
    {
        $requested = SearchText::requestedLanguage($text);
        if ($requested) {
            $conversation->forceFill(['language' => $requested])->save();

            return $requested;
        }
        // Follow the language of the customer's LATEST message (they may open with "ai agent" and continue in Hinglish).
        // A short, neutral message ("vps", "ok", "ai agent") keeps the current language instead of flipping it to English.
        $detected = SearchText::language($text);
        $words = preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $decisive = $detected !== 'en'
            || count($words) >= 4
            || self::isHello($text)
            || self::smallTalk($text) !== null
            || ($detected === 'en' && count($words) >= 2 && (bool) preg_match('/\b(i|you|we|what|how|where|when|why|which|can|could|would|please|tell|show|need|want|help|price|cost|plans?|buy|register|transfer|compare|difference)\b/i', $text));
        if (! $conversation->language || ($decisive && $conversation->language !== $detected)) {
            $conversation->forceFill(['language' => $detected])->save();
        }

        return $conversation->language ?? 'en';
    }

    private static function isGreetingOnly(string $text): bool
    {
        return (bool) preg_match('/^\s*(hi+|hello+|hey+|namaste|namaskar|good\s+(morning|afternoon|evening|night)|नमस्ते|ok|okay|thanks?|thank\s+you|thx|dhanyavaad|shukriya)[\s!.,]*$/iu', $text);
    }

    /** [customer asks about (regex), FAQ question/category is about (regex), score boost]. */
    private const INTENT_BOOSTS = [
        // "sales team ka number kya hai", "whatsapp number", "call kaise kare": the contact details, not a product FAQ.
        ['/\b(number|nambar|numbr|phone|mobile|call|contact|contect|helpline|sampark|baat)\b|\bwhats\s*app?\s+(no|number)\b|\bnumber\b.*\bwhats\s*app?\b|नंबर|नम्बर|फोन|फ़ोन|संपर्क|कॉल|व्हाट्सएप/iu', '/\b(contact|phone)\b/i', 1.6],
        // Customer test, 2 Dec 2026: each line below fixes a question that got the wrong FAQ.
        ['/\b(rank|ranking|google|traffic)\b/i', '/\bseo\b/i', 1.2],                                         // "google pe rank kaise aaye"
        ['/\bfree\s+domain\b|\bdomain\s+free\b/i', '/\bhosting\s+plans\b/i', 1.4],                          // free domain comes with yearly hosting
        ['/\bemail\b.*\b(bana\w*|create|new|id)\b|\b(bana\w*|create)\b.*\bemail\b/i', '/\bemail\s+address\b/i', 1.4], // "email id banani hai"
        ['/\b(konsa|kaunsa|kaun\s*sa|which|best|suggest)\b.*\bplan\b|\bplan\b.*\b(konsa|kaunsa|which)\b/i', '/\bhosting\s+plans\b/i', 1.2],
        ['/\b(activat\w*|activ|how\s+long|delivery|kitni\s+der|kitne\s+time|kab\s+tak|kab\s+milega)\b/i', '/\bactivat/i', 1.4],
        ['/\b(kitne\s+saal|kab\s+se|kaun\s+chala\w*|company\s+(kaun|ke\s+baare|kitni)|about\s+(you|us|the\s+company)|who\s+are\s+you|how\s+old|years?\s+in\s+business|owner|malik|experience)\b/i', '/\babout\b/i', 1.4],
        ['/\b(office|address|pata|kahan|kaha|location)\b/i', '/\bcontact\b/i', 1.0],
        ['/\b(aapk[aie]|apk[aie]|your|company\s+k[aie]|support|sales)\b.*\be?mail(\s*id)?\b|\be?mail(\s*id)?\b.*\b(aapk[aie]|apk[aie]|your)\b/i', '/\bcontact\b/i', 2.0], // "mail id kya hai aapki"
        ['/\bwebsite\b.*\b(ban\w*|develop\w*|design\w*)\b|\b(ecommerce|e-commerce|online\s+store)\b/i', '/\bbuild websites\b/i', 1.4],
        ['/^(?!.*\b(vps|n8n|hermes|agent|seo|domain|email|ban\w*)\b).*\bplans?\b/i', '/\bhosting\s+plans\b/i', 1.2], // a plan with no product named = hosting
        ['/\b(want|need|chahiye|chahie|chaiye|lena|leni|purchase)\b/i', '/\bhosting\s+plans\b/i', 0.8],      // "wordpress hosting chahiye"
        // Training round 3 (2 Dec 2026).
        ['/^(?!.*\b(vps|n8n|hermes|agent)\b).*\b(starter|basic|pro\s+business|cloud\s+(starter|growth|enterprise)|bandwidth|storage|nvme|ssd|litespeed|kitni\s+website)\b/i', '/\bhosting\s+plans\b/i', 1.5],
        ['/\b(24\s*(x|\/)?\s*7|24\s+ghante|background|always\s+on|band\s+to\s+nahi)\b/i', '/\b24\/7|background\b/i', 1.2],
        ['/\b(web\s*ui|dashboard|terminal|ssh|putty)\b/i', '/\b(web\s+ui|ssh)\b/i', 1.4],
        ['/\b(migrat\w*|shift\s+karni|move\s+my)\b/i', '/\bmigration\b/i', 1.5],
        ['/\b(gmail|google\s+workspace|zoho|outlook)\b/i', '/\b(dns|mx)\b/i', 1.5],
        ['/\b(expire\w*|expiry)\b/i', '/\brenewal\b/i', 1.2],
        ['/\b(uptime|sla|response\s+time|kitni\s+der\s+me\s+reply|jawab)\b/i', '/\buptime\b/i', 1.6],
        ['/\b(sunday|saturday|night|raat|timing|timings|office\s+hours)\b/i', '/\bcontact\b/i', 1.4],
        ['/\b(yearly|annual|monthly)\b/i', '/\bhosting\s+plans\b/i', 0.6],
        // "free trial", "setup fee", "dedicated server": no approved answer, so no look-alike FAQ either (team answers).
        ['/\b(trial|demo)\b/i', '/^(?!.*\btrial\b)/s', -2.5],
        ['/\b(fees?|charges?)\b/i', '/\bowner\s+setup\b/i', -2.5],
        ['/^(?!.*\b(error|down|nahi|nahin|nhi|not|issue|problem|403|500|khul|slow|blank|crash|hack\w*)\b)/i', '/\b(error|forbidden)\b/i', -2.0],
        // A problem report ("site slow hai", "email nahi aa raha", "hosting kaam nhi kr rha") needs a troubleshooting FAQ; sales FAQs step back.
        ['/\b(slow|down|error|not\s+(working|opening|loading)|ka?am\s+(nahi|nahin|nhi)\s+(kar|kr)\w*|(nahi|nahin|nhi)\s+(chal|khul|aa|ho|mil|kar|kr|load|open|work)\w*|(chal|khul|open|load|work|aa|send|login)\s+(nahi|nahin|nhi)\w*|band\s+(hai|ho\s+gaya)|ruk\s+gaya|atak\s+gaya|kharab|issue|problem|dikk?at|hack\w*|malware|virus)\b/i', '/^(?!.*\b(error|fix|why|troubleshoot|slow|down|not\s+working|issue|problem)\b)/s', -2.5],
        ['/\bslow\b/i', '/^(?!.*\b(slow|speed|performance)\b)/s', -1.5],                                    // slowness is not an error page
        // "i want a domain", "mujhe domain chahiye", "sabse sasta": a buying intent is best met by the FAQ that lists options and prices.
        ['/\b(want|need|chahiye|chahie|chaiye|chiaye|chahiya|lena|leni|cheap|cheapest|sasta|sasti|saste|sabse|rate|rates|kitna|kitne|kitni|kimat|keemat)\b|चाहिए|सस्ता|सस्ते|सबसे|कीमत|दाम|कितने|कितना/iu', '/\b(price|prices|pricing|extensions?)\b/i', 0.8],
        ['/\b(plan|plans|price|pricing|cost|kitna|kimat)\b/i', '/\b(plan|plans|price|pricing|cost|package)\b/i', 0.6],
        ['/\b(editor|login|canvas|access|open|khol)\b/i', '/\b(editor|login|canvas|access|sign\s*in)\b/i', 0.8],
        ['/\b(webhook|telegram|whatsapp)\b/i', '/\b(webhook|telegram|whatsapp)\b/i', 1.2],
        ['/\b(upgrade|scale|cpu|vcpu|ram|resource)\b/i', '/\b(upgrade|scale|cpu|vcpu|ram|resource)\b/i', 1.0],
        ['/\b(services?|offer|provide)\b.*\b(offer|provide|list|kya\s+kya|what)\b|\b(kya\s+kya)\b.*\b(service|services|milta|dete)\b/i', '/\babout\b/i', 1.5],
    ];

    /** Remove the company's own name words from a lower-cased FAQ text before literal matching. */
    private static function withoutBrand(string $text, array $brand): string
    {
        foreach ($brand as $b) {
            if (mb_strlen($b) >= 4) {
                $text = preg_replace('/' . preg_quote($b, '/') . '/u', ' ', $text) ?? $text;
            }
        }

        return $text;
    }

    /** @return array<int, string> adjacent query-term pairs ("ai agent", "web host") */
    private static function phrases(array $terms): array
    {
        $out = [];
        for ($i = 0; $i + 1 < count($terms); $i++) {
            $out[] = $terms[$i] . ' ' . $terms[$i + 1];
        }

        return $out;
    }

    /** True when any 3+ character query term appears literally in the haystack (question/category text). */
    private static function literalHit(array $terms, string $haystack): bool
    {
        foreach ($terms as $t) {
            if (mb_strlen($t) >= 3 && str_contains($haystack, $t)) {
                return true;
            }
        }

        return false;
    }

    /** Deterministic FAQ match (no LLM cost). Robust scoring across questions, categories, and keywords. */
    public static function faqMatch(?Property $property, string $text): ?Faq
    {
        if (! $property) {
            return null;
        }

        $faqs = Cache::remember("prop_faqs_all_{$property->id}", 60, fn () => $property->faqs()->where('is_active', true)->get());
        if ($faqs->isEmpty()) {
            return null;
        }

        $cleanText = mb_strtolower(trim($text));
        $q = SearchText::terms($cleanText);
        $brand = SearchText::terms(($property->site_name ?? '') . ' ' . self::brand($property));
        $q = array_values(array_diff($q, $brand));
        if (empty($q)) {
            return null;
        }

        // Distinctive keywords that carry high domain and product affinity
        $distinctiveKeywords = [
            'n8n' => ['n8n', 'automation', 'vps'],
            'hermes' => ['hermes', 'agent', 'vps'],
            'herm' => ['hermes', 'agent', 'vps'],
            'nameserver' => ['nameserver', 'ns1', 'ns2', 'point'],
            'dns' => ['dns', 'record', 'cname', 'txt'],
            'cpanel' => ['cpanel', 'control panel', 'login'],
            'wordpress' => ['wordpress', 'wp'],
            'ssl' => ['ssl', 'https', 'certificate'],
            'webmail' => ['email', 'webmail', 'mailbox'],
            'backup' => ['backup', 'restore', 'jetbackup'],
            'refund' => ['refund', 'money back'],
            'wallet' => ['wallet', 'add money', 'balance'],
            'inode' => ['inode', 'file count', 'usage'],
            'whois' => ['whois', 'privacy'],
            'migration' => ['migration', 'migrate', 'transfer site'],
            'webhook' => ['webhook', 'telegram', 'whatsapp'],
            '2fa' => ['2fa', 'two-factor', 'authentication'],
        ];

        $best = null;
        $bestScore = 0.0;

        foreach ($faqs as $faq) {
            $fQuestionTerms = array_values(array_diff(SearchText::terms($faq->question), $brand));
            $fCategoryTerms = array_values(array_diff(SearchText::terms($faq->category ?? ''), $brand));

            // 1. Direct Question Match: fraction of query terms present in question
            $qInQuestion = count(array_intersect($q, $fQuestionTerms));
            $questionRatio = count($q) > 0 ? ($qInQuestion / count($q)) : 0.0;

            // 2. Direct Category Match: fraction of query terms in category
            $qInCategory = count(array_intersect($q, $fCategoryTerms));
            $categoryRatio = count($q) > 0 ? ($qInCategory / count($q)) : 0.0;

            // 3. Substring / Literal matches in question, category, answer. The company's own name is removed first:
            // otherwise "host" (from "hosting") is found inside "SaluteHost" in EVERY question and skews the ranking.
            $rawQuestion = self::withoutBrand(mb_strtolower($faq->question), $brand);
            $rawAnswer = self::withoutBrand(mb_strtolower($faq->answer), $brand);
            $rawCategory = self::withoutBrand(mb_strtolower($faq->category ?? ''), $brand);

            $substringHits = 0.0;
            foreach ($q as $term) {
                if (mb_strlen($term) >= 3) {
                    if (str_contains($rawQuestion, $term)) {
                        $substringHits += 1.0;
                    } elseif (str_contains($rawCategory, $term)) {
                        $substringHits += 0.8;
                    } elseif (str_contains($rawAnswer, $term)) {
                        $substringHits += 0.3;
                    }
                }
            }
            $subRatio = count($q) > 0 ? ($substringHits / count($q)) : 0.0;

            // Accuracy guard: a match must share at least one real term with the FAQ question or category.
            // A hit found only inside the answer body is too weak to answer a customer with.
            if ($qInQuestion === 0 && $qInCategory === 0 && ! self::literalHit($q, $rawQuestion . ' ' . $rawCategory)) {
                continue;
            }

            $score = ($questionRatio * 1.5) + ($categoryRatio * 0.8) + ($subRatio * 0.7);

            // Multi-word product names ("ai agent", "web hosting") the customer typed that the FAQ's own question or
            // category names: a strong, data-driven signal of what the customer is asking about.
            $headPlain = ' ' . preg_replace('/[^\p{L}\p{N}]+/u', ' ', $rawQuestion . ' ' . $rawCategory) . ' ';
            foreach (self::phrases($q) as $phrase) {
                if (str_contains($headPlain, ' ' . $phrase)) {
                    $score += 1.0;
                }
            }

            // Distinctive Keyword Boost
            foreach ($distinctiveKeywords as $kw => $aliases) {
                if (in_array($kw, $q, true) || str_contains($cleanText, $kw)) {
                    if (str_contains($rawQuestion, $kw) || str_contains($rawCategory, $kw)) {
                        $score += 1.0;
                    }
                }
            }

            // Intent boosts are data-driven: they favour FAQs whose OWN question/category talks about the
            // same topic. No FAQ ids/positions are hard-coded, so one company's FAQ list can never skew another's.
            $faqHead = $rawQuestion . ' ' . $rawCategory;
            foreach (self::INTENT_BOOSTS as [$askPattern, $faqPattern, $boost]) {
                if (preg_match($askPattern, $cleanText) && preg_match($faqPattern, $faqHead)) {
                    $score += $boost;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $faq;
            }
        }

        return ($bestScore >= 0.65) ? $best : null;
    }
}
