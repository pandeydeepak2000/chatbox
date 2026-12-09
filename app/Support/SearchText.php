<?php

namespace App\Support;

/**
 * Normalises customer questions and knowledge text into comparable search terms.
 * Handles English, Hindi (Devanagari) and Roman Hinglish filler words and common hosting typos.
 */
class SearchText
{
    private const STOP = [
        'the', 'log', 'is', 'are', 'was', 'were', 'be', 'been', 'how', 'to', 'what', 'can', 'i', 'do', 'does', 'did', 'you', 'your', 'my', 'me', 'in', 'on',
        'a', 'an', 'and', 'or', 'of', 'it', 'its', 'please', 'pls', 'plz', 'help', 'want', 'need', 'give', 'show', 'tell', 'about', 'for', 'with',
        'this', 'that', 'there', 'here', 'some', 'any', 'from', 'where', 'when', 'why', 'who', 'which', 'will', 'would', 'could', 'should', 'have',
        'has', 'had', 'not', 'no', 'yes', 'hi', 'hello', 'hey', 'thanks', 'thank', 'sir', 'madam', 'ji', 'at', 'by', 'as', 'if', 'so', 'we', 'our', 'us',
        'english', 'hindi', 'hinglish', 'language', 'explain', 'translate', 'repeat', 'bolo', 'boliye', 'likho', 'kro', 'kijiye',
        // Roman Hinglish
        'kya', 'hai', 'hain', 'ho', 'kaise', 'kaisa', 'karein', 'karo', 'karna', 'karni', 'kar', 'mera', 'meri', 'mere', 'aur', 'ko', 'se', 'ke', 'ki',
        'ka', 'mein', 'me', 'par', 'pe', 'bataao', 'batao', 'bataye', 'bataiye', 'chahiye', 'gaye', 'gaya', 'mujhe', 'humko', 'aap', 'apna', 'apne',
        'kyun', 'kab', 'kaha', 'kahan', 'nahi', 'nahin', 'nhi', 'haan', 'bhai', 'please', 'kr', 'krna', 'krdo', 'kardo', 'rha', 'rhi', 'rhe', 'raha', 'rahi', 'rahe', 'tha', 'thi',
        'sakte', 'sakta', 'sakti', 'skte', 'skta', 'hota', 'hoti', 'hote', 'hum', 'koi', 'kuch', 'bata', 'batana', 'samjhao', 'liye', 'lie', 'wala', 'wali', 'wale',
        // Hindi (Devanagari)
        'है', 'हैं', 'का', 'की', 'के', 'को', 'में', 'से', 'और', 'क्या', 'कैसे', 'मेरा', 'मेरी', 'मुझे', 'आप', 'पर', 'यह', 'वह', 'था', 'थी', 'करना', 'करें', 'कृपया',
    ];

    /** Meaningful two-letter terms that survive the short-word filter. */
    private const SHORT_TERMS = ['ai', 'ip', 'os', 'ui'];

    private const SYNONYMS = [
        'pass' => 'password', 'pwd' => 'password', 'passwrd' => 'password', 'passwords' => 'password',
        'bill' => 'invoice', 'invoices' => 'invoice', 'reciept' => 'receipt', 'billing' => 'invoice',
        'ns' => 'nameserver', 'nameservers' => 'nameserver', 'ns1' => 'nameserver', 'ns2' => 'nameserver',
        'wp' => 'wordpress', 'domian' => 'domain', 'domin' => 'domain', 'doain' => 'domain', 'domains' => 'domain',
        'puchase' => 'purchase', 'purhcase' => 'purchase', 'buy' => 'purchase', 'kharidna' => 'purchase', 'kharid' => 'purchase',
        'tranfer' => 'transfer', 'migrate' => 'transfer', 'migration' => 'transfer',
        'cert' => 'ssl', 'certificate' => 'ssl', 'https' => 'ssl',
        'webmail' => 'email', 'mail' => 'email', 'mailbox' => 'email', 'emails' => 'email',
        'cpannel' => 'cpanel', 'refunds' => 'refund', 'payments' => 'payment', 'upi' => 'payment',
        'renewal' => 'renew', 'renewing' => 'renew', 'expire' => 'renew', 'expired' => 'renew', 'expiry' => 'renew',
        'slae' => 'sales', 'sale' => 'sales', 'seles' => 'sales', 'salse' => 'sales', 'sells' => 'sales',
        'nambar' => 'number', 'numbr' => 'number', 'numer' => 'number', 'contect' => 'contact', 'contac' => 'contact', 'conatct' => 'contact',
        'shift' => 'transfer', 'card' => 'payment', 'cards' => 'payment', 'netbanking' => 'payment', 'gpay' => 'payment', 'phonepe' => 'payment', 'paytm' => 'payment', 'वेबसाइट' => 'website', 'wapas' => 'refund', 'wapis' => 'refund', 'ट्रांसफर' => 'transfer', 'कंपनी' => 'company', 'saal' => 'years', 'sal' => 'years', 'call' => 'phone', 'calling' => 'phone', 'rank' => 'seo', 'ranking' => 'seo', 'नंबर' => 'number', 'नम्बर' => 'number', 'फोन' => 'phone', 'फ़ोन' => 'phone', 'सस्ता' => 'cheapest',
        'mobile' => 'phone','helpline' => 'phone', 'whatsap' => 'whatsapp', 'watsapp' => 'whatsapp', 'whatsaap' => 'whatsapp',
        'servers' => 'server', 'websites' => 'website', 'site' => 'website', 'sites' => 'website',
        'डोमेन' => 'domain', 'होस्टिंग' => 'hosting', 'पासवर्ड' => 'password', 'ईमेल' => 'email', 'भुगतान' => 'payment',
    ];

    /** @return array<int, string> unique normalised terms */
    public static function terms(string $text): array
    {
        $text = mb_strtolower($text);
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($words as $w) {
            $w = self::SYNONYMS[$w] ?? $w;
            // Two-letter words are noise, except a few product terms customers really search for ("ai agent", "ip").
            $keepShort = in_array($w, self::SHORT_TERMS, true);
            if (in_array($w, self::STOP, true) || mb_strlen($w) < 2 || (mb_strlen($w) < 3 && ! $keepShort && ! preg_match('/\p{Devanagari}/u', $w))) {
                continue;
            }
            // light stemming for English plurals / -ing
            if (preg_match('/^[a-z]{5,}$/', $w)) {
                $w = preg_replace('/(ing|es|s)$/', '', $w) ?: $w;
            }
            $out[$w] = true;
        }

        return array_keys($out);
    }

    public static function keywordString(string $text): string
    {
        return implode(' ', self::terms($text));
    }

    /** en | hi (Devanagari) | hi-Latn (Roman Hinglish) */
    public static function language(string $text): string
    {
        if (preg_match('/\p{Devanagari}/u', $text)) {
            return 'hi';
        }
        $words = preg_split('/[^a-z]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hinglish = ['hai', 'hain', 'kya', 'kaise', 'mera', 'meri', 'mujhe', 'nahi', 'karna', 'karo', 'chahiye', 'kyun', 'aap', 'bhai', 'batao', 'kab', 'raha', 'rahi', 'gaya', 'mein', 'ho', 'ji', 'krna', 'kardo',
            'kaun', 'kal', 'aaj', 'kahan', 'kaha', 'kitna', 'kitne', 'kuch', 'bata', 'batana', 'sakta', 'sakte', 'karein', 'kijiye', 'nahin', 'nhi', 'rha', 'rhi', 'rhe', 'accha', 'achha', 'theek', 'wala', 'wali', 'kaisa', 'kaisi', 'lekin', 'magar', 'abhi', 'bahut', 'bohot', 'jeetega', 'kyu', 'kyon', 'hoga', 'hogi', 'tha', 'thi',
            'namaste', 'namaskar', 'haan', 'bhi', 'kar', 'kr', 'kro', 'bolo', 'samajh', 'samjha', 'chahie', 'chaiye', 'chiaye', 'madad', 'lena', 'leni', 'milega', 'milta', 'kitni', 'konsa', 'kaunsa', 'dijiye', 'bataiye', 'bataye', 'humko', 'hamara', 'aapka', 'aapki', 'apna', 'apne', 'thik', 'sasta', 'sasti', 'saste', 'paisa', 'paise', 'wapas', 'wapis', 'yaar', 'dost', 'bhaiya', 'baat', 'karni',
            'tu', 'tum', 'chutiya', 'bakwas', 'bakwaas', 'pagal', 'ghatiya', 'bc', 'mc', 'bsdk', 'harami', 'kamina', 'bewakoof', 'bekar', 'bekaar'];
        $strong = ['chahiye', 'chahie', 'chaiye', 'chiaye', 'kya', 'kaise', 'mujhe', 'humko', 'nahi', 'nahin', 'nhi', 'rha', 'rhi', 'batao', 'bataiye', 'bataye', 'samjhao', 'dijiye', 'milega', 'kitna', 'kitne', 'kitni', 'konsa', 'kaunsa', 'sasta', 'sasti', 'saste', 'wapas', 'wapis', 'namaste', 'namaskar', 'shukriya', 'dhanyavaad',
            'chutiya', 'bakwas', 'bakwaas', 'pagal', 'ghatiya', 'bsdk', 'harami', 'kamina', 'bewakoof'];
        $hits = count(array_intersect($words, $hinglish));

        return ($hits >= 2 || ($hits >= 1 && count($words) <= 4) || count(array_intersect($words, $strong)) >= 1) ? 'hi-Latn' : 'en';
    }

    /** Explicit "reply in X" requests. */
    public static function requestedLanguage(string $text): ?string
    {
        $t = mb_strtolower(trim($text));
        if (preg_match('/\b(reply|answer|talk|speak|write|chat|switch|use|continue|explain|translate)\b.{0,40}\b(to\s+|in\s+)?english\b|\b(in\s+english|to\s+english)\b|\benglish\s+(me|mein)\b|^\s*(please\s+|pls\s+|plz\s+|only\s+|in\s+)?english(\s+(please|pls|plz|only))?[\s!?.]*$/u', $t)) {
            return 'en';
        }
        if (preg_match('/\b(reply|answer|talk|speak|write|chat|switch|use|continue|explain|translate)\b.{0,40}\b(to\s+|in\s+)?hindi\b|\b(in\s+hindi|to\s+hindi)\b|\bhindi\s+(me|mein)\b|^\s*(please\s+|pls\s+|plz\s+|only\s+|in\s+)?hindi(\s+(please|pls|plz|only))?[\s!?.]*$|हिंदी\s+में|^\s*हिंदी[\s!?.]*$/u', $t)) {
            return 'hi';
        }
        if (preg_match('/\bhinglish\b|\broman\s+hindi\b/u', $t)) {
            return 'hi-Latn';
        }

        return null;
    }

    /** Explicit request for another language supported by the AI assistant (e.g. Marathi, Bengali). */
    public static function requestedOtherLanguage(string $text): ?string
    {
        $t = mb_strtolower(trim($text));
        $langs = 'bengali|bangla|marathi|tamil|telugu|gujarati|urdu|punjabi|kannada|malayalam|odia|oriya|nepali|arabic|spanish|french|german';
        if (preg_match('/\b(talk|speak|reply|answer|write|chat|switch|in|me|mein|please|pls|plz|only)\b.{0,20}\b(' . $langs . ')\b|\b(' . $langs . ')\b.{0,20}\b(me|mein|please|pls|plz|only|batao|bolo|baat)\b|^\s*(' . $langs . ')[\s!?.]*$/u', $t, $m)) {
            $raw = $m[2] ?: ($m[3] ?: ($m[5] ?? ''));
            if ($raw !== '') {
                return ucfirst($raw);
            }
        }

        return null;
    }

    /** True when the message is solely asking to switch conversation language (no product/support question). */
    public static function isLanguageSwitchOnly(string $text): bool
    {
        if (self::requestedLanguage($text) === null && self::requestedOtherLanguage($text) === null) {
            return false;
        }
        $t = mb_strtolower(trim($text));
        $strip = [
            'talk', 'speak', 'reply', 'answer', 'write', 'chat', 'switch', 'use', 'continue', 'change', 'language', 'lang',
            'in', 'to', 'only', 'please', 'pls', 'plz', 'can', 'could', 'you', 'u', 'we', 'me', 'mein', 'batao', 'bataiye',
            'bataye', 'bolo', 'boliye', 'likho', 'karo', 'kro', 'kijiye', 'kar', 'baat', 'english', 'hindi', 'hinglish',
            'roman', 'sir', 'madam', 'ji', 'bhai', 'ok', 'okay', 'just', 'from', 'now', 'on',
            'bengali', 'bangla', 'marathi', 'tamil', 'telugu', 'gujarati', 'urdu', 'punjabi', 'kannada', 'malayalam',
            'odia', 'oriya', 'nepali', 'arabic', 'spanish', 'french', 'german',
            'हिंदी', 'में', 'बात', 'करें', 'करो', 'बोलो', 'लिखो', 'बताओ', 'कृपया', 'सिर्फ',
        ];
        $words = preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $remaining = array_diff($words, $strip);

        return count($remaining) === 0;
    }

    /** True when the message only asks to repeat/translate/explain the previous reply in a requested language. */
    public static function asksToTranslatePrevious(string $text): bool
    {
        if (self::requestedLanguage($text) === null) {
            return false;
        }
        $t = mb_strtolower($text);
        if (! preg_match('/\b(explain|translate|repeat|again|same|that|this|samjhao|samjha|batao)\b/u', $t)) {
            return false;
        }
        $nonMeta = array_diff(self::terms($text), ['again', 'same', 'previous', 'answer', 'reply', 'samjha', 'samjhao']);

        return count($nonMeta) === 0;
    }
}
