<?php
/**
 * The server-side consent gate of the public endpoint (POST dfss/v1/collect).
 *
 * The browser asks the banner before sending. The server used to let a request through whenever it
 * found no consent cookie, and the event left stamped 'granted': a bare POST on a site running our own
 * banner reached Google Analytics without anybody having agreed to anything (dotsland.com, 10/12/2026).
 *
 * When our own banner is on, its cookie IS the answer: no valid cookie means nobody agreed.
 *
 * Run: php tests/test-consent-gate.php
 */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['dfss_options'] = array();
function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['dfss_options']) ? $GLOBALS['dfss_options'][$name] : $default;
}
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }
function sanitize_text_field($v) { return is_string($v) ? trim($v) : ''; }

require __DIR__ . '/../includes/class-dfss-consent.php';

$ok = 0;
$fail = 0;
function t($name, $cond)
{
    global $ok, $fail;
    if ($cond) { $ok++; echo "  ok  $name\n"; } else { $fail++; echo "  FAIL $name\n"; }
}
function dfcc_cookie($marketing)
{
    return base64_encode(json_encode(array(
        'consent_uid' => 'x', 'policy_version' => '1.1',
        'categories' => array('necessary' => true, 'analytics' => true, 'marketing' => $marketing),
    )));
}
function gate($opts, $cookies)
{
    $_COOKIE = $cookies;

    return DFSS_Consent::has_consent($opts);
}

$required = array('require_consent' => 1);
$fresh = array();
$off = array('require_consent' => 0);

echo "-- our banner is not installed: unchanged\n";
t('no tool, no cookie: the browser gate decides', gate($required, array()) === true);
t('another tool refused: refused', gate($required, array('cmplz_marketing' => 'deny')) === false);
t('another tool accepted: accepted', gate($required, array('cmplz_marketing' => 'allow')) === true);
$GLOBALS['dfss_options']['dfcc_settings'] = array('enabled' => 'yes');
t('settings left behind by a banner no longer active do not count', gate($required, array()) === true);

define('DFCC_VERSION', '1.0.8');

echo "-- our banner is on\n";
t('no cookie: refused', gate($required, array()) === false);
t('no cookie, fresh install: refused', gate($fresh, array()) === false);
t('unrelated cookies only: refused', gate($required, array('_ga' => 'GA1.1.1.2', 'pll_language' => 'fr')) === false);
t('empty cookie: refused', gate($required, array('dfcc_consent' => '')) === false);
t('unreadable cookie: refused', gate($required, array('dfcc_consent' => '!!not-base64!!')) === false);
t('cookie without categories: refused', gate($required, array('dfcc_consent' => base64_encode('{"a":1}'))) === false);
t('marketing refused: refused', gate($required, array('dfcc_consent' => dfcc_cookie(false))) === false);
t('marketing accepted: accepted', gate($required, array('dfcc_consent' => dfcc_cookie(true))) === true);
t('a cookie left by an earlier consent tool does not stand in for ours', gate($required, array('cmplz_marketing' => 'allow')) === false);
t('consent not required: accepted', gate($off, array()) === true);
t('an array sent as the cookie is refused, without an error', gate($required, array('dfcc_consent' => array('x'))) === false);

echo "-- our banner is installed but switched off: it shows nothing, so it answers nothing\n";
$GLOBALS['dfss_options']['dfcc_settings'] = array('enabled' => 'no');
t('switched off, no cookie: the browser gate decides', gate($required, array()) === true);
t('switched off, another tool accepted: accepted', gate($required, array('cmplz_marketing' => 'allow')) === true);
$GLOBALS['dfss_options']['dfcc_settings'] = 'junk';
t('unreadable settings count as switched off', gate($required, array()) === true);
unset($GLOBALS['dfss_options']['dfcc_settings']);
t('no settings count as switched off', gate($required, array()) === true);

echo "-- the WordPress Consent API stays in charge when our banner is off\n";
if (!function_exists('wp_has_consent')) { // declared here, not hoisted to the top of the file
    function wp_has_consent($category) { return $category === 'marketing' && !empty($GLOBALS['wp_consent']); }
}
t('API refuses: refused', gate($required, array()) === false);
$GLOBALS['wp_consent'] = true;
t('API accepts: accepted', gate($required, array()) === true);
$GLOBALS['dfss_options']['dfcc_settings'] = array('enabled' => 'yes');
t('our banner on and unanswered wins over the API, as in the browser', gate($required, array()) === false);

echo "-- purchases and logins read the same answer\n";
function verdict($opts, $cookies)
{
    $_COOKIE = $cookies;

    return DFSS_Consent::server_verdict($opts);
}
t('banner unanswered: denied, whatever the API says', verdict($required, array()) === 'denied');
t('banner unanswered, cookie of an earlier tool: denied', verdict($required, array('cmplz_marketing' => 'allow')) === 'denied');
t('banner accepted: granted', verdict($required, array('dfcc_consent' => dfcc_cookie(true))) === 'granted');
t('banner refused: denied', verdict($required, array('dfcc_consent' => dfcc_cookie(false))) === 'denied');
t('not required: not_required', verdict($off, array()) === 'not_required');
$GLOBALS['dfss_options']['dfcc_settings'] = array('enabled' => 'no');
t('banner off, API accepts: granted', verdict($required, array()) === 'granted');
$GLOBALS['wp_consent'] = false;
t('banner off, API refuses: denied', verdict($required, array()) === 'denied');

echo "\n$ok passed, $fail failed\n";
exit($fail ? 1 : 0);
