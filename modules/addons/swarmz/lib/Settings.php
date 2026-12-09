<?php
/**
 * Swarmz Reseller Console — what the console's settings forms save.
 *
 * Every setting keeps the tbladdonmodules row (module "swarmz") and the key
 * it has always had, so a value saved by an earlier version — in WHMCS's own
 * addon Configure screen or in the console — is read and kept as it is.
 *
 * The clean*() functions are pure: they take what the admin posted and what
 * is saved now, and return the values to save plus a note for every field
 * whose typed value was not saved as typed (and why). The console shows each
 * note next to its field. test/settings-clean.php drives them.
 *
 * @copyright Swarmz Labs Ltd.
 * @license MIT
 */

namespace WHMCS\Module\Addon\Swarmz;

if (!defined('WHMCS')) {
    die('You cannot access this file directly.');
}

class Settings
{
    /** Setting keys (tbladdonmodules.setting). Never rename: existing installs store their values under these. */
    const BUTTON_LABEL = 'Editor Button Label';
    const CREDIT_TERM = 'Credit Term';
    const SUPPORT_URL = 'Support URL';
    const METER_SECRET = 'Meter Cron Secret';
    const CLIENT_THEME = 'Client Theme';
    const COLOR_SCHEME = 'Color Scheme';
    const ACCENT_COLOR = 'Accent Color';
    const CHECKOUT_FLOW = 'Checkout Flow';
    const EXPRESS_ON = 'Express Signup';
    const EXPRESS_TOS = 'Express ToS URL';
    const EXPRESS_MIN_PASSWORD = 'Express Min Password';
    const EXPRESS_PRODUCTS = 'Express Products';
    const EXPRESS_SITES = 'Express Sites';
    const EXPRESS_CEILING = 'Express Hourly Ceiling';

    const MAX_LABEL = 40;
    const MAX_TERM = 30;

    const THEMES = ['classic', 'swarmz', 'cupertino', 'pulse', 'carbon', 'editorial'];
    const SCHEMES = ['theme', 'mono', 'orange', 'green', 'red', 'blue', 'pink'];
    const FLOWS = ['invoice', 'standard', 'lagom'];

    /**
     * The settings that WHMCS's own addon Configure screen held up to 1.28.0.
     * Only an admin with WHMCS's "Configure Addon Modules" permission may
     * change them; for any other console admin they are left as saved.
     */
    const CONFIGURE_ONLY = [self::BUTTON_LABEL, self::CREDIT_TERM, self::SUPPORT_URL, self::METER_SECRET];

    /** The pattern a support or terms link has to match: an http(s) web address. */
    const WEB_LINK = '#^https?://[^\s<>"]+$#i';

    /**
     * The Settings page: customer wording, service panel look, advanced.
     *
     * Posted keys: label, term, support, theme, scheme, hex, flow,
     * meter_secret (blank keeps the saved one), meter_secret_clear.
     *
     * $mayConfigure: the admin has WHMCS's "Configure Addon Modules"
     * permission. Without it the CONFIGURE_ONLY settings are left out of the
     * result (their saved values stay), whatever was posted for them, and
     * note "locked" says so when something was posted for them.
     *
     * @param array<string,mixed>  $post
     * @param array<string,string> $current saved values by setting key
     * @return array{values:array<string,string>, notes:array<string,string>}
     */
    public static function cleanGeneral(array $post, array $current, bool $mayConfigure = false): array
    {
        $values = [];
        $notes = [];
        $str = function (string $k) use ($post): string {
            return isset($post[$k]) && is_scalar($post[$k]) ? trim((string) $post[$k]) : '';
        };

        if (!$mayConfigure) {
            $tried = ($str('label') !== '' && $str('label') !== trim((string) ($current[self::BUTTON_LABEL] ?? '')))
                || ($str('term') !== '' && $str('term') !== trim((string) ($current[self::CREDIT_TERM] ?? '')))
                || ($str('support') !== '' && $str('support') !== trim((string) ($current[self::SUPPORT_URL] ?? '')))
                || $str('meter_secret') !== ''
                || !empty($post['meter_secret_clear']);
            $values = self::cleanLook($str, $current, $notes);
            if ($tried) {
                $notes['locked'] = 'The editor button label, the name for credits, the support link and the meter cron secret '
                    . 'were not changed: only an admin with WHMCS&rsquo;s &ldquo;Configure Addon Modules&rdquo; permission can change them.';
            }
            return ['values' => $values, 'notes' => $notes];
        }

        $label = self::oneLine($str('label'));
        if (self::len($label) > self::MAX_LABEL) {
            $label = self::cut($label, self::MAX_LABEL);
            $notes['label'] = 'Shortened to ' . self::MAX_LABEL . ' characters so it fits on the button.';
        }
        $values[self::BUTTON_LABEL] = $label;

        $term = self::oneLine($str('term'));
        if (self::len($term) > self::MAX_TERM) {
            $term = self::cut($term, self::MAX_TERM);
            $notes['term'] = 'Shortened to ' . self::MAX_TERM . ' characters.';
        }
        $values[self::CREDIT_TERM] = $term;

        $support = $str('support');
        if ($support === '' || preg_match(self::WEB_LINK, $support)) {
            $values[self::SUPPORT_URL] = $support;
        } else {
            // The link saved before is kept only when it is a web address itself.
            $prev = trim((string) ($current[self::SUPPORT_URL] ?? ''));
            $values[self::SUPPORT_URL] = preg_match(self::WEB_LINK, $prev) ? $prev : '';
            $notes['support'] = 'Not saved: a support link has to be a web address that starts with https:// (or http://). '
                . ($values[self::SUPPORT_URL] !== '' ? 'The link you had is kept.' : 'No link is shown for now.');
        }

        $values += self::cleanLook($str, $current, $notes);

        // The secret is never shown again: a blank field keeps what is saved.
        $secret = $str('meter_secret');
        if (!empty($post['meter_secret_clear'])) {
            $values[self::METER_SECRET] = '';
            if ((string) ($current[self::METER_SECRET] ?? '') !== '') {
                $notes['meter_secret'] = 'The saved secret was removed.';
            }
        } elseif ($secret !== '') {
            if (preg_match('/\s/', $secret)) {
                $values[self::METER_SECRET] = (string) ($current[self::METER_SECRET] ?? '');
                $notes['meter_secret'] = 'Not saved: a secret has no spaces. The saved one is kept.';
            } else {
                $values[self::METER_SECRET] = $secret;
            }
        } else {
            $values[self::METER_SECRET] = (string) ($current[self::METER_SECRET] ?? '');
        }

        return ['values' => $values, 'notes' => $notes];
    }

    /**
     * Layout, colour, accent colour and pack checkout: settings every console
     * admin could change before, so they need no extra permission.
     *
     * @param callable             $str   posted text by key, trimmed
     * @param array<string,string> $current
     * @param array<string,string> $notes  receives a note per refused value
     * @return array<string,string>
     */
    private static function cleanLook(callable $str, array $current, array &$notes): array
    {
        $values = [];
        $theme = strtolower($str('theme'));
        if (in_array($theme, self::THEMES, true)) {
            $values[self::CLIENT_THEME] = $theme;
        } else {
            $values[self::CLIENT_THEME] = self::pick((string) ($current[self::CLIENT_THEME] ?? ''), self::THEMES, 'classic');
            if ($theme !== '') {
                $notes['theme'] = 'That layout does not exist, so the layout you had is kept.';
            }
        }

        $scheme = strtolower($str('scheme'));
        if (in_array($scheme, self::SCHEMES, true)) {
            $values[self::COLOR_SCHEME] = $scheme;
        } else {
            $values[self::COLOR_SCHEME] = self::pick((string) ($current[self::COLOR_SCHEME] ?? ''), self::SCHEMES, 'theme');
            if ($scheme !== '') {
                $notes['scheme'] = 'That colour does not exist, so the colour you had is kept.';
            }
        }

        $hex = $str('hex');
        if ($hex === '') {
            $values[self::ACCENT_COLOR] = '';
        } elseif (preg_match('/^#?[0-9a-fA-F]{6}$/', $hex)) {
            $values[self::ACCENT_COLOR] = '#' . strtolower(ltrim($hex, '#'));
        } else {
            $prev = trim((string) ($current[self::ACCENT_COLOR] ?? ''));
            $prev = preg_match('/^#?[0-9a-fA-F]{6}$/', $prev) ? '#' . ltrim($prev, '#') : '';
            $values[self::ACCENT_COLOR] = $prev;
            $notes['hex'] = 'Not saved: &ldquo;' . self::esc($hex) . '&rdquo; is not a colour code like #7c3aed. '
                . ($prev !== '' ? 'Your colour ' . self::esc($prev) . ' is kept.' : 'The colour dot you picked is used.');
        }

        $flow = strtolower($str('flow'));
        if (in_array($flow, self::FLOWS, true)) {
            $values[self::CHECKOUT_FLOW] = $flow;
        } else {
            $values[self::CHECKOUT_FLOW] = self::pick((string) ($current[self::CHECKOUT_FLOW] ?? ''), self::FLOWS, 'invoice');
            if ($flow !== '') {
                $notes['flow'] = 'That checkout does not exist, so the one you had is kept.';
            }
        }

        return $values;
    }

    /**
     * The on-the-spot sign-up form on the Prompt Box page.
     *
     * Posted keys: enabled, tos_url, min_password, pids[] (ticked product ids).
     * $products: pid => ['name' => string, 'free' => bool], every product of
     * the module. Express Products is left out of the result when there is no
     * product (nothing could be ticked, so the saved choice stays).
     *
     * @param array<string,mixed>            $post
     * @param array<int,array<string,mixed>> $products
     * @param array<string,string>           $current
     * @return array{values:array<string,string>, notes:array<string,string>}
     */
    public static function cleanExpress(array $post, array $products, array $current): array
    {
        $values = [];
        $notes = [];
        $values[self::EXPRESS_ON] = !empty($post['enabled']) ? 'on' : 'off';

        $tos = isset($post['tos_url']) && is_scalar($post['tos_url']) ? trim((string) $post['tos_url']) : '';
        if ($tos === '' || preg_match(self::WEB_LINK, $tos)) {
            $values[self::EXPRESS_TOS] = $tos;
        } else {
            $prev = trim((string) ($current[self::EXPRESS_TOS] ?? ''));
            $prev = preg_match('#^https?://#i', $prev) ? $prev : '';
            $values[self::EXPRESS_TOS] = $prev;
            $notes['tos_url'] = 'Not saved: the terms link has to be a web address that starts with https:// (or http://). '
                . ($prev !== '' ? 'The link you had is kept.' : 'Visitors are not asked to agree to terms for now.');
        }

        $prevMin = filter_var($current[self::EXPRESS_MIN_PASSWORD] ?? 8, FILTER_VALIDATE_INT);
        $prevMin = $prevMin === false ? 8 : max(6, min(64, (int) $prevMin));
        $raw = isset($post['min_password']) && is_scalar($post['min_password']) ? trim((string) $post['min_password']) : '';
        $min = filter_var($raw, FILTER_VALIDATE_INT);
        if ($raw === '') {
            $min = $prevMin;
        } elseif ($min === false) {
            $min = $prevMin;
            $notes['min_password'] = 'Not saved: &ldquo;' . self::esc($raw) . '&rdquo; is not a whole number. It stays at ' . $prevMin . '.';
        } elseif ((int) $min < 6) {
            $notes['min_password'] = 'You typed ' . (int) $min . '. The shortest allowed is 6, so 6 was saved.';
            $min = 6;
        } elseif ((int) $min > 64) {
            $notes['min_password'] = 'You typed ' . (int) $min . '. The longest allowed is 64, so 64 was saved.';
            $min = 64;
        }
        $values[self::EXPRESS_MIN_PASSWORD] = (string) (int) $min;

        if (!empty($products)) {
            $ticked = [];
            $posted = isset($post['pids']) && is_array($post['pids']) ? $post['pids'] : [];
            foreach ($posted as $v) {
                if (is_scalar($v) && (int) $v > 0) {
                    $ticked[(int) $v] = true;
                }
            }
            $chosen = [];
            $refused = [];
            foreach ($products as $pid => $p) {
                $pid = (int) $pid;
                if (!isset($ticked[$pid])) {
                    continue;
                }
                if (!empty($p['free'])) {
                    $chosen[] = $pid;
                } else {
                    $refused[] = '&ldquo;' . self::esc((string) ($p['name'] ?? ('#' . $pid))) . '&rdquo;';
                }
            }
            $values[self::EXPRESS_PRODUCTS] = implode(',', $chosen);
            if (!empty($refused)) {
                $notes['pids'] = implode(', ', $refused) . (count($refused) === 1 ? ' has' : ' have')
                    . ' a price, so ' . (count($refused) === 1 ? 'it' : 'they') . ' cannot skip the checkout and '
                    . (count($refused) === 1 ? 'was' : 'were') . ' not ticked.';
            }
        }

        // Other websites that carry the box: host names, one per line.
        if (array_key_exists('sites', $post)) {
            $kept = [];
            $bad = [];
            $typed = is_scalar($post['sites']) ? (string) $post['sites'] : '';
            foreach (preg_split('/[\s,]+/', $typed) ?: [] as $entry) {
                if ($entry === '') {
                    continue;
                }
                $host = self::siteHost($entry);
                if ($host !== '') {
                    $kept[$host] = $host;
                } else {
                    $bad[] = '&ldquo;' . self::esc(self::cut($entry, 60)) . '&rdquo;';
                }
            }
            $kept = array_values($kept);
            if (count($kept) > 20) {
                $notes['sites'] = 'Only the first 20 websites were saved.';
                $kept = array_slice($kept, 0, 20);
            }
            $values[self::EXPRESS_SITES] = implode("\n", $kept);
            if (!empty($bad)) {
                $bad = array_slice($bad, 0, 5);
                $notes['sites'] = implode(', ', $bad) . (count($bad) === 1 ? ' is' : ' are')
                    . ' not a website address and ' . (count($bad) === 1 ? 'was' : 'were')
                    . ' left out. Type a name like www.example.com, one per line.';
            }
        }

        // Sign-ups per hour from all visitors together.
        if (array_key_exists('hourly', $post)) {
            $prevCeiling = filter_var($current[self::EXPRESS_CEILING] ?? 60, FILTER_VALIDATE_INT);
            $prevCeiling = $prevCeiling === false ? 60 : max(1, min(1000, (int) $prevCeiling));
            $rawCeiling = is_scalar($post['hourly']) ? trim((string) $post['hourly']) : '';
            $ceiling = filter_var($rawCeiling, FILTER_VALIDATE_INT);
            if ($rawCeiling === '') {
                $ceiling = $prevCeiling;
            } elseif ($ceiling === false) {
                $ceiling = $prevCeiling;
                $notes['hourly'] = 'Not saved: &ldquo;' . self::esc(self::cut($rawCeiling, 20)) . '&rdquo; is not a whole number. It stays at ' . $prevCeiling . '.';
            } elseif ((int) $ceiling < 1) {
                $notes['hourly'] = 'You typed ' . (int) $ceiling . '. The lowest allowed is 1, so 1 was saved.';
                $ceiling = 1;
            } elseif ((int) $ceiling > 1000) {
                $notes['hourly'] = 'You typed ' . (int) $ceiling . '. The highest allowed is 1000, so 1000 was saved.';
                $ceiling = 1000;
            }
            $values[self::EXPRESS_CEILING] = (string) (int) $ceiling;
        }

        return ['values' => $values, 'notes' => $notes];
    }

    /**
     * The host name (with a port when one is given) of a website as typed:
     * "example.com", "www.example.com:8443" or a full address. '' when it is
     * not one. Same reading as the provisioning module's Helpers::siteHost().
     */
    public static function siteHost(string $entry): string
    {
        $entry = strtolower(trim($entry));
        if ($entry === '') {
            return '';
        }
        $entry = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $entry);
        $entry = (string) preg_replace('#[/?\#].*$#', '', $entry);
        $entry = rtrim($entry, '.');
        if (!preg_match('/^(?=.{1,253}(?::\d{1,5})?$)[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+(:\d{1,5})?$/', $entry)) {
            return '';
        }
        return $entry;
    }

    private static function pick(string $v, array $allowed, string $default): string
    {
        $v = strtolower(trim($v));
        return in_array($v, $allowed, true) ? $v : $default;
    }

    private static function oneLine(string $s): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s);
        return trim((string) $s);
    }

    private static function len(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    private static function cut(string $s, int $n): string
    {
        return rtrim(function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n));
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
