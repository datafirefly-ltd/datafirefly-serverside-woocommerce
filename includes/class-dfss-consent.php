<?php
/**
 * Consent gate (GDPR). The browser gate is primary; this server check is defense in depth.
 */
if (!defined('ABSPATH')) {
    exit;
}

class DFSS_Consent
{
    /**
     * Is consent gating switched on for this shop?
     *
     * @param array $opts Plugin options.
     *
     * @return bool
     */
    public static function is_required($opts)
    {
        // ON by default: absence of the key (fresh install) means "require".
        return !isset($opts['require_consent']) || !empty($opts['require_consent']);
    }

    /**
     * The verdict the confirmation page hands to the tracker for a purchase.
     *
     * Asks "is consent required?" first, exactly as the server does when it sends the purchase
     * (DFSS_Event_Builder::purchase_consent). Reading the verdict stored on the order directly made an old
     * order stored as 'denied', on a shop that has since switched gating off, go to GA4 twice: once by
     * the server (not required) and once by the browser (denied). An empty verdict leaves the purchase to
     * the server, which never counts it twice.
     *
     * @param array $opts   Plugin options.
     * @param mixed $stored The verdict stored on the order (_dfss_consent).
     *
     * @return string 'granted'|'denied'|'not_required'|'' (unknown)
     */
    public static function page_purchase_verdict($opts, $stored)
    {
        if (!self::is_required(is_array($opts) ? $opts : array())) {
            return 'not_required';
        }
        $stored = is_string($stored) ? $stored : '';

        return ($stored === 'granted' || $stored === 'denied') ? $stored : '';
    }

    /**
     * Server-side consent decision for an incoming beacon.
     *
     * @param array $opts Plugin options.
     *
     * @return bool True if the event may be forwarded.
     */
    public static function has_consent($opts)
    {
        if (!self::is_required($opts)) {
            return true;
        }

        // Null: the site's consent tool leaves nothing a server can read (Usercentrics, Klaro...). Only
        // the browser can ask it, and it did before sending.
        return self::visitor_answer() !== false;
    }

    /**
     * Consent verdict for server-built events (purchase, login): no readable signal means 'denied'.
     *
     * @param array $opts Plugin options.
     *
     * @return string 'granted'|'denied'|'not_required'
     */
    public static function server_verdict($opts)
    {
        if (!self::is_required($opts)) {
            return 'not_required';
        }

        return self::visitor_answer() === true ? 'granted' : 'denied';
    }

    /**
     * The visitor's answer on marketing, as far as a server can read it. Same order as the browser.
     *
     * @return bool|null true accepted, false refused or not answered yet, null nothing readable.
     */
    private static function visitor_answer()
    {
        // DataFirefly Cookie Consent (our own banner), read its cookie server-side (fixed name
        // "dfcc_consent", base64 JSON).
        $dfcc = self::dfcc_marketing_consent();
        if ($dfcc !== null) {
            return $dfcc;
        }
        // 2.34.3: our banner is on and left no valid answer, so nobody agreed. It always writes its
        // cookie before the tracker may send, and the browser refuses in that case too.
        if (self::dfcc_banner_on()) {
            return false;
        }

        if (function_exists('wp_has_consent')) {
            // The official API. If marketing consent is explicitly denied we drop the event regardless
            // of what the browser claimed.
            return (bool) wp_has_consent('marketing');
        }

        // Every other consent tool, read from its own cookie.
        return self::dfssCmpFromCookies($_COOKIE);
    }

    /**
     * Is our own banner shown on this site? Installed is not enough: switched off in its settings, it
     * loads nothing and answers nothing.
     *
     * @return bool
     */
    private static function dfcc_banner_on()
    {
        if (!defined('DFCC_VERSION') && !class_exists('DataFirefly\\CookieConsent\\Plugin')) {
            return false;
        }
        $settings = get_option('dfcc_settings', array());

        return is_array($settings) && isset($settings['enabled']) && $settings['enabled'] === 'yes';
    }

    /**
     * Marketing-consent decision from the DataFirefly Cookie Consent cookie, read server-side.
     *
     * @return bool|null
     */
    private static function dfcc_marketing_consent()
    {
        if (empty($_COOKIE['dfcc_consent'])) {
            return null;
        }
        $raw = base64_decode(sanitize_text_field(wp_unslash($_COOKIE['dfcc_consent'])), true);
        if (!$raw) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['categories']) || !is_array($data['categories'])) {
            return null;
        }

        return !empty($data['categories']['marketing']);
    }

    /**
     * Whether the WP Consent API plugin/feature is active.
     *
     * @return bool
     */
    public static function has_wp_consent_api()
    {
        return function_exists('wp_has_consent') && function_exists('wp_set_consent');
    }

    /**
     * Best-effort detection of a known consent banner, for the client config.
     *
     * @return string One of: 'wp_consent_api', 'complianz', 'cookiebot',
     *                'tcf', '' (none detected).
     */
    public static function detect_cmp()
    {
        // DataFirefly Cookie Consent (our own banner), preferred when active.
        if (defined('DFCC_VERSION') || class_exists('DataFirefly\\CookieConsent\\Plugin')) {
            return 'dfcc';
        }
        if (self::has_wp_consent_api()) {
            return 'wp_consent_api';
        }
        // Complianz exposes cmplz_* and the constant below.
        if (defined('cmplz_plugin') || function_exists('cmplz_has_consent')) {
            return 'complianz';
        }
        // Cookiebot plugin.
        if (defined('CYBOT_COOKIEBOT_PLUGIN_VERSION') || class_exists('Cookiebot_WP')) {
            return 'cookiebot';
        }

        // IAB TCF can only be confirmed in the browser (__tcfapi); we can't detect it reliably from
        // PHP, so the tracker probes for it.
        return '';
    }

    /**
     * The config the PHP layer hands to the JS tracker.
     *
     * @param array $opts Plugin options.
     *
     * @return array{required:bool,cmp:string,hasWpConsentApi:bool,holdMinutes:int,clickIdPassthrough:bool,googleMode:string,consentRegion:string,adsDataRedaction:bool}
     */
    public static function js_config($opts)
    {
        return array(
            'required' => self::is_required($opts),
            'cmp' => self::detect_cmp(),
            'hasWpConsentApi' => self::has_wp_consent_api(),
            'holdMinutes' => max(0, min(1440, isset($opts['consent_hold_minutes']) ? (int) $opts['consent_hold_minutes'] : 0)),
            'clickIdPassthrough' => !isset($opts['clickid_passthrough']) || (int) $opts['clickid_passthrough'] !== 0,
            'googleMode' => (isset($opts['google_consent_mode']) && $opts['google_consent_mode'] === 'advanced') ? 'advanced' : 'basic',
            'consentRegion' => (isset($opts['consent_default_region']) && $opts['consent_default_region'] === 'eea') ? 'eea' : 'all',
            'adsDataRedaction' => !isset($opts['ads_data_redaction']) || (int) $opts['ads_data_redaction'] !== 0,
        );
    }

    // ---- DFSS-CONSENT-COOKIES:BEGIN (generated — do not edit here) --------
    // ---------------------------------------------------------------------
    // Shared server-side consent detection.
    //
    // The browser tracker and the PHP layer are two different gates on the
    // same shop, and they were reading different things. Unifying only the
    // browser would have made it worse, not better: a PrestaShop shop running
    // Cookiebot would start sending its page views (the browser gate now
    // understands Cookiebot) while its purchases stayed blocked (the PHP gate
    // still only understood tarteaucitron) — the two gates disagreeing about
    // the same visitor, and the most valuable event the one that goes missing.
    //
    // So the PHP layer gets the same treatment: one implementation, generated
    // into all three connectors by the dispatcher's sync-consent-core.py, and
    // a test that fails when the copies drift.
    //
    // What a server CAN read is cookies, so that is what this does. Several
    // consent tools write a plainly readable verdict; those are covered. Two
    // are deliberately NOT:
    //
    //   - Usercentrics keeps its verdict per service under names that change
    //     between versions. Guessing would produce a confident wrong answer,
    //     which is worse here than no answer.
    //   - Klaro and Osano's JS-only setups leave nothing server-readable.
    //
    // For those, this returns null and the caller falls back to its own
    // platform signal — exactly as before. Nothing regresses.
    // ---------------------------------------------------------------------

    /**
     * Marketing consent as the CMP wrote it into a cookie.
     *
     * @param mixed $cookies usually $_COOKIE, or the framework's cookie bag
     *
     * @return bool|null true/false when a tool we understand answered, null
     *                   when none of them is present
     */
    public static function dfssCmpFromCookies($cookies)
    {
        if (!is_array($cookies) || empty($cookies)) {
            return null;
        }

        $get = function ($name) use ($cookies) {
            return isset($cookies[$name]) && is_scalar($cookies[$name])
                ? (string) $cookies[$name]
                : '';
        };

        // Cookiebot. The value is JSON-ish but not valid JSON (unquoted keys),
        // so it is matched textually rather than decoded.
        $v = $get('CookieConsent');
        if ($v !== '') {
            $v = urldecode($v);
            if (preg_match('/marketing\s*:\s*(true|false)/i', $v, $m)) {
                return strtolower($m[1]) === 'true';
            }
        }

        // Complianz writes one cookie per category.
        $v = $get('cmplz_marketing');
        if ($v !== '') {
            return strtolower(trim($v)) === 'allow';
        }

        // CookieYes.
        $v = $get('cookieyes-consent');
        if ($v !== '') {
            $v = urldecode($v);
            if (preg_match('/advertisement\s*:\s*(yes|no)/i', $v, $m)) {
                return strtolower($m[1]) === 'yes';
            }
        }

        // OneTrust / CookiePro. C0004 is their own id for "Targeting Cookies"
        // and is the default in every template they ship.
        $v = $get('OptanonConsent');
        if ($v !== '') {
            $v = urldecode($v);
            if (strpos($v, 'C0004') !== false) {
                return strpos($v, 'C0004:1') !== false;
            }
        }

        // Osano.
        $v = $get('osano_consentmanager');
        if ($v !== '') {
            $v = urldecode($v);
            if (preg_match('/MARKETING["\']?\s*[:=]\s*["\']?(ACCEPT|DENY)/i', $v, $m)) {
                return strtoupper($m[1]) === 'ACCEPT';
            }
        }

        // Cookiehub.
        $v = $get('cookiehub');
        if ($v !== '') {
            $v = urldecode($v);
            if (preg_match('/marketing["\']?\s*:\s*["\']?(true|1|false|0)/i', $v, $m)) {
                return in_array(strtolower($m[1]), ['true', '1'], true);
            }
        }

        // Borlabs Cookie: real JSON, "consents" keyed by category.
        $v = $get('borlabs-cookie');
        if ($v !== '') {
            $json = json_decode(urldecode($v), true);
            if (is_array($json)) {
                $consents = isset($json['consents']) && is_array($json['consents'])
                    ? $json['consents']
                    : $json;
                if (array_key_exists('marketing', $consents)) {
                    $marketing = $consents['marketing'];

                    return !empty($marketing);
                }
            }
        }

        // Iubenda: one cookie per site id, so the name has to be searched for.
        foreach ($cookies as $name => $raw) {
            if (strpos((string) $name, '_iub_cs-') !== 0 || !is_scalar($raw)) {
                continue;
            }
            $json = json_decode(urldecode((string) $raw), true);
            if (is_array($json) && isset($json['purposes']) && is_array($json['purposes'])) {
                // Purpose 4 is "Targeting & Advertising".
                if (array_key_exists(4, $json['purposes'])) {
                    return !empty($json['purposes'][4]);
                }
                if (array_key_exists('4', $json['purposes'])) {
                    return !empty($json['purposes']['4']);
                }
            }
        }

        // IAB TCF v2, last because decoding it costs the most and every CMP
        // above that also speaks TCF has already answered.
        $v = $get('euconsent-v2');
        if ($v !== '') {
            $tcf = self::dfssCmpTcfPurposes($v);
            if ($tcf !== null) {
                return $tcf;
            }
        }

        return null;
    }

    /**
     * Purposes 3 AND 4 of an IAB TCF v2 consent string.
     *
     * The core string is a fixed bit layout, so the two bits we need sit at
     * known offsets: 6 (version) + 36 (created) + 36 (lastUpdated) + 12 (cmpId)
     * + 12 (cmpVersion) + 6 (consentScreen) + 12 (consentLanguage) + 12
     * (vendorListVersion) + 6 (tcfPolicyVersion) + 1 (isServiceSpecific) + 1
     * (useNonStandardTexts) + 12 (specialFeatureOptIns) = 152, then 24 purpose
     * bits. Purpose N is bit 152 + (N - 1).
     *
     * Returns null on anything that does not decode, never false: a string we
     * failed to read is not a refusal.
     *
     * @param string $tc
     *
     * @return bool|null
     */
    private static function dfssCmpTcfPurposes($tc)
    {
        // Only the core segment, which is everything before the first dot.
        $core = explode('.', (string) $tc);
        $core = $core[0];
        if ($core === '') {
            return null;
        }
        $b64 = strtr($core, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $bits = base64_decode($b64, true);
        if (!is_string($bits) || strlen($bits) < 22) {
            return null; // 176 bits are needed to reach purpose 24
        }
        // Version must be 2; anything else is not this layout.
        if (((ord($bits[0]) >> 2) & 0x3F) !== 2) {
            return null;
        }
        $bit = function (int $n) use ($bits) {
            return (ord($bits[(int) floor($n / 8)]) >> (7 - ($n % 8))) & 1;
        };

        return $bit(152 + 2) === 1 && $bit(152 + 3) === 1;
    }
    // ---- DFSS-CONSENT-COOKIES:END ---------------------------------------
}
