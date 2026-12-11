<?php
declare(strict_types=1);

const STATE = '/var/cpanel/mailjet-relay';
const ROUTES = STATE . '/routes';
const CONFIG = '/etc/exim.conf';
const API = 'https://api.mailjet.com/v3/REST';
const DMARC_STARTER_POLICY = 'v=DMARC1; p=none;';

if (($_SERVER['REMOTE_USER'] ?? '') !== 'root' || posix_geteuid() !== 0) {
    http_response_code(403);
    exit('Root WHM access required.');
}
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header("Content-Security-Policy: object-src 'none'; form-action 'self'; base-uri 'none'");
require_once '/usr/local/cpanel/php/WHM.php';
session_save_path(STATE . '/sessions');
session_name('mailjet_relay');
session_start(['cookie_secure' => true, 'cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
session_write_close();

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dnsProvider(string $domain): array {
    $zone = $domain;
    while (substr_count($zone, '.') > 0) {
        $records = @dns_get_record($zone . '.', DNS_NS);
        if ($records === false) {
            break;
        }
        $nameservers = array_filter(array_column($records, 'target'));
        if ($nameservers) {
            $cloudflare = array_filter($nameservers, static function (string $host): bool {
                return (bool) preg_match('/\.(?:ns\.cloudflare\.com|cloudflare\.net)\.?$/iD', $host);
            });
            return [
                'provider' => count($cloudflare) === count($nameservers) ? 'Cloudflare' : 'Other or custom nameservers',
                'zone' => $zone,
                'nameservers' => implode(', ', $nameservers),
            ];
        }
        $zone = substr($zone, strpos($zone, '.') + 1);
    }
    return ['provider' => 'Could not identify DNS provider', 'zone' => '', 'nameservers' => ''];
}

function lookup(string $path): array {
    $entries = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $fields = explode(':', $line, 2);
        if (count($fields) === 2) {
            $entries[trim($fields[0])] = trim($fields[1]);
        }
    }
    return $entries;
}

function writeRoutes(array $entries): void {
    $lines = '';
    foreach ($entries as $name => $value) {
        $lines .= "$name: $value\n";
    }
    $temp = tempnam(STATE, '.routes-');
    if ($temp === false) {
        throw new RuntimeException('Could not stage routing settings.');
    }
    try {
        if (file_put_contents($temp, $lines) !== strlen($lines) ||
            !chgrp($temp, 'mail') || !chmod($temp, 0640) || !rename($temp, ROUTES)) {
            throw new RuntimeException('Could not save routing settings.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function api(array $settings, string $method, string $path, ?array $body = null): array {
    if (!isset($settings['_key'], $settings['_secret'])) {
        throw new RuntimeException('Save Mailjet credentials first.');
    }
    $request = curl_init(API . $path);
    $options = [
        CURLOPT_USERPWD => $settings['_key'] . ':' . $settings['_secret'],
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        $options[CURLOPT_POSTFIELDS] = json_encode((object) ($body ?? []), JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($request, $options);
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    if ($response === false || $status < 200 || $status >= 300) {
        throw new RuntimeException($status ? "Mailjet returned HTTP $status." : 'Could not connect to Mailjet.');
    }
    return json_decode($response, true, 512, JSON_THROW_ON_ERROR)['Data'] ?? [];
}

function senders(array $settings): array {
    return array_column(api($settings, 'GET', '/sender?Limit=100'), null, 'Email');
}

function mailboxStatus(string $domain, string $account, bool $suspended, bool $local): string {
    if (!$local) {
        return 'External mail';
    }
    if ($suspended) {
        return 'No active mailboxes';
    }

    $user = posix_getpwnam($account);
    if ($user === false) {
        return 'Mailbox status unavailable';
    }
    $etc = $user['dir'] . '/etc';
    $shadow = $etc . '/' . $domain . '/shadow';
    if (!is_file($shadow)) {
        return 'No active mailboxes';
    }
    $entries = @file($shadow, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($entries === false) {
        return 'Mailbox status unavailable';
    }
    foreach ($entries as $entry) {
        $fields = explode(':', $entry, 3);
        $mailbox = $fields[0];
        $password = $fields[1] ?? '';
        if ($mailbox !== '' && $password !== '' && !str_starts_with($password, '!')
            && !is_file($etc . '/.' . $mailbox . '@' . $domain . '.suspended_incoming')) {
            return '';
        }
    }
    return 'No active mailboxes';
}

function probeRoute(string $sender, string $recipient): string {
    $output = [];
    exec('/usr/bin/timeout 3 /usr/sbin/exim -f ' . escapeshellarg($sender)
        . ' -bt -- ' . escapeshellarg($recipient) . ' 2>/dev/null', $output, $status);
    return $status === 0 ? implode("\n", $output) : '';
}

function isMailjetRoute(string $result): bool {
    return (bool) preg_match('/router = mailjet_relay_router, transport = mailjet_relay_smtp\b/', $result);
}

function sendTestEmail(string $domain, mixed $recipient): string {
    if (!is_string($recipient) || strlen($recipient) > 254 ||
        !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid recipient email address.');
    }
    $sender = 'postmaster@' . $domain;
    if (!isMailjetRoute(probeRoute($sender, $recipient))) {
        throw new RuntimeException('Exim does not select Mailjet for this recipient. Enter an external test address.');
    }
    $id = 'mailjet-test-' . bin2hex(random_bytes(8)) . '@' . $domain;
    $email = "From: $sender\r\nTo: $recipient\r\nSubject: Mailjet relay test for $domain\r\n"
        . 'Date: ' . date(DATE_RFC2822) . "\r\nMessage-ID: <$id>\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
        . "This test was submitted through Mailjet Relay in WHM for $domain.\r\n";
    $process = proc_open(
        ['/usr/bin/timeout', '10', '/usr/sbin/exim', '-odb', '-oi', '-f', $sender, '--', $recipient],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start Exim.');
    }
    $written = fwrite($pipes[0], $email);
    fclose($pipes[0]);
    $status = proc_close($process);
    if ($written !== strlen($email) || $status !== 0) {
        throw new RuntimeException('Exim did not confirm submission. Check the mail queue before trying again.');
    }
    return "Test queued for $recipient. Message-ID: $id";
}

function currentRoute(string $domain, string $account, array $settings, array $smtp2go, bool $installed): string {
    if (($settings[$domain] ?? '') === 'enabled') {
        if (!$installed) {
            return 'Mailjet enabled · router missing';
        }
        $result = probeRoute('probe@' . $domain, 'postmaster@gmail.com');
        if (isMailjetRoute($result)) {
            return 'Mailjet';
        }
        if (preg_match('/router = sendbysmarthostsrouter(?:_user)?,/', $result)) {
            return 'SMTP2GO · Mailjet bypassed';
        }
        return 'Mailjet enabled · route unverified';
    }
    foreach ([$domain, $account] as $name) {
        $labels = explode('.', $name);
        while (count($labels) > 0) {
            if (isset($smtp2go[$name]) || isset($smtp2go['*.' . implode('.', $labels)])) {
                return 'SMTP2GO rule';
            }
            array_shift($labels);
        }
    }
    return 'Existing Exim route';
}

$localDomains = array_fill_keys(file('/etc/localdomains', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], true);
$domains = lookup('/etc/userdomains');
unset($domains['*']);
ksort($domains);
$smtp2go = lookup('/etc/exim_smtp2go');
$config = file_get_contents(CONFIG);
$installed = is_string($config) && str_contains($config, "\nmailjet_relay_router:\n");
$smtp2goRouter = is_string($config) ? strpos($config, "\nsendbysmarthostsrouter:\n") : false;
$mailjetRouter = $installed ? strpos($config, "\nmailjet_relay_router:\n") : false;
$eximReady = $installed
    && str_contains($config, "\nmailjet_relay_plain:\n")
    && str_contains($config, "\nmailjet_relay_smtp:\n")
    && ($smtp2goRouter === false || $mailjetRouter < $smtp2goRouter);
$ownershipReady = false;
$setupChecked = false;
$message = '';
$activeDomain = '';
$detail = [];
$provider = [];
$senders = [];
$lock = fopen(STATE . '/lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    http_response_code(503);
    exit('Routing settings are unavailable.');
}
$settings = lookup(ROUTES);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        $action = $_POST['action'] ?? '';
        $domain = $_POST['domain'] ?? '';
        if ($action === 'save') {
            $key = $_POST['key'] ?? '';
            $secret = $_POST['secret'] ?? '';
            if (count(array_diff_key($settings, array_flip(['_key', '_secret']))) > 0) {
                throw new RuntimeException('Disable Mailjet on enabled domains before changing credentials.');
            }
            foreach ([$key, $secret] as $credential) {
                if (!is_string($credential) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $credential)) {
                    throw new RuntimeException('Enter a valid API key and secret.');
                }
            }
            $candidate = ['_key' => $key, '_secret' => $secret];
            $senders = senders($candidate);
            writeRoutes($candidate);
            $settings = $candidate;
            $message = 'Connection verified and credentials saved.';
        } elseif ($action === 'refresh') {
            $senders = senders($settings);
            $message = 'Mailjet sender status refreshed.';
        } else {
            if (!is_string($domain) || !isset($domains[$domain]) ||
                !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain)) {
                throw new RuntimeException('Select a cPanel domain.');
            }
            $activeDomain = $domain;
            if ($action === 'disable') {
                unset($settings[$domain]);
                writeRoutes($settings);
                $message = "Mailjet routing disabled for $domain.";
            } elseif (in_array($action, ['provider', 'register', 'records', 'check', 'activate', 'enable', 'test_email'], true)) {
                $detail = ['Domain' => $domain];
                if (!$eximReady) {
                    throw new RuntimeException('Exim relay configuration needs attention before setup can continue.');
                }
                $provider = dnsProvider($domain);
                $senders = senders($settings);
                $setupChecked = true;
                $address = '*@' . $domain;
                if ($action === 'register') {
                    if (isset($senders[$address])) {
                        $message = "$domain is already registered in Mailjet.";
                    } else {
                        api($settings, 'POST', '/sender', ['Email' => $address]);
                        $message = "$domain was added to Mailjet. Verify the domain before enabling routing.";
                        $senders = senders($settings);
                    }
                }
                $sender = $senders[$address] ?? null;
                if (isset($sender['ID'])) {
                    $dnsPath = '/dns/' . rawurlencode($domain);
                    if ($action === 'check') {
                        api($settings, 'POST', $dnsPath . '/check');
                    }
                    $dns = api($settings, 'GET', $dnsPath)[0] ?? [];
                    $active = strtolower((string) ($sender['Status'] ?? '')) === 'active';
                    $ownerName = (string) ($dns['OwnerShipTokenRecordName'] ?? '');
                    $ownerToken = (string) ($dns['OwnerShipToken'] ?? '');
                    $ownershipReady = $active || ($ownerName !== '' && $ownerToken !== '' &&
                        in_array($ownerToken, array_column(@dns_get_record($ownerName, DNS_TXT) ?: [], 'txt'), true));
                    $authenticationReady = ($dns['SPFStatus'] ?? '') === 'OK' && ($dns['DKIMStatus'] ?? '') === 'OK';
                    if ($action === 'activate' && !$active) {
                        if (!$ownershipReady || !$authenticationReady) {
                            $message = 'Complete the DNS checks before activating this domain.';
                        } else {
                            try {
                                api($settings, 'POST', '/sender/' . (int) $sender['ID'] . '/validate');
                                $senders = senders($settings);
                                $active = strtolower((string) ($senders[$address]['Status'] ?? '')) === 'active';
                                $message = $active ? "$domain is active in Mailjet." : 'Mailjet activation is pending. Try again shortly.';
                            } catch (RuntimeException $e) {
                                $message = 'Mailjet could not confirm activation. Check DNS and try again. ' . $e->getMessage();
                            }
                        }
                    }
                    if ($action === 'enable') {
                        if (!$active || !$authenticationReady) {
                            $message = 'Activate the domain and pass SPF and DKIM checks before enabling routing.';
                        } else {
                            $settings[$domain] = 'enabled';
                            writeRoutes($settings);
                            $message = "Mailjet routing enabled for $domain.";
                        }
                    }
                    if ($action === 'test_email') {
                        if (($settings[$domain] ?? '') !== 'enabled' || !$active || !$authenticationReady) {
                            $message = 'Activate the domain, verify SPF and DKIM, and enable Mailjet routing before sending a test.';
                        } else {
                            try {
                                $message = sendTestEmail($domain, $_POST['recipient'] ?? '');
                            } catch (RuntimeException $e) {
                                $message = $e->getMessage();
                            }
                        }
                    }
                    $dmarcRecords = @dns_get_record('_dmarc.' . $domain . '.', DNS_TXT);
                    $dmarcPolicy = '';
                    if ($dmarcRecords !== false) {
                        $policies = preg_grep('/^v=DMARC1(?:\s*;|$)/i', array_column($dmarcRecords, 'txt'));
                        if (count($policies) === 1 &&
                            preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\s*(?:;|$)/i', reset($policies), $match)) {
                            $dmarcPolicy = strtolower($match[1]);
                        }
                    }
                    $dmarcStatus = $dmarcPolicy !== '' ? 'Published (p=' . $dmarcPolicy . ')'
                        : ($dmarcRecords === false ? 'DNS lookup unavailable'
                            : (count($policies) === 0 ? 'No domain record found' : 'Check DMARC record'));
                    $spfRecords = preg_grep('/^v=spf1(?:\s|$)/i',
                        array_column(@dns_get_record($domain . '.', DNS_TXT) ?: [], 'txt'));
                    $detail = [
                        'Domain' => $domain,
                        'Mailjet sender status' => (string) ($senders[$address]['Status'] ?? 'Unknown'),
                        'Ownership TXT name' => (string) ($dns['OwnerShipTokenRecordName'] ?? ''),
                        'Ownership TXT value' => (string) ($dns['OwnerShipToken'] ?? ''),
                        'SPF name' => $domain,
                        'Published SPF value' => implode("\n", $spfRecords),
                        'SPF status' => (string) ($dns['SPFStatus'] ?? 'Unknown'),
                        'SPF value to merge into existing record' => (string) ($dns['SPFRecordValue'] ?? ''),
                        'DKIM status' => (string) ($dns['DKIMStatus'] ?? 'Unknown'),
                        'DKIM name' => (string) ($dns['DKIMRecordName'] ?? ''),
                        'DKIM value' => (string) ($dns['DKIMRecordValue'] ?? ''),
                        'DMARC status' => $dmarcStatus,
                        'DMARC name' => '_dmarc.' . $domain,
                        'Published DMARC value' => implode("\n", $policies ?? []),
                    ];
                } elseif (in_array($action, ['check', 'activate', 'enable', 'test_email'], true)) {
                    $message = 'Add this sending domain to Mailjet first.';
                }
            } else {
                throw new RuntimeException('Unknown action.');
            }
        }
    }
} catch (RuntimeException $e) {
    $message = $e->getMessage();
} catch (Throwable $e) {
    $message = 'The request could not be completed.';
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
$fragment = ($_POST['mailjet_fragment'] ?? '') === '1';
if ($fragment && $activeDomain === '') {
    http_response_code(400);
    exit('No domain selected.');
}
if (!$fragment) {
WHM::header('Mailjet Relay', 1, 0);
$credentialsSaved = isset($settings['_key'], $settings['_secret']);
?>
<style>
.mj-relay{max-width:1260px;margin:0 auto;padding:12px 0 32px}
.mj-relay h1{margin:0 0 18px}
.mj-relay h2,.mj-relay h3{margin:0}
.mj-relay .mj-card{border:1px solid #d7dfe9;border-radius:8px;margin:0 0 18px;padding:16px;background:#fff;color:#202a39}
.mj-relay summary{cursor:pointer}
.mj-relay summary:focus-visible{outline:2px solid #2464aa;outline-offset:2px}
.mj-relay .mj-toolbar,.mj-relay .mj-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px}
.mj-relay .mj-toolbar{justify-content:space-between}
.mj-relay .mj-toolbar form,.mj-relay .mj-actions form{margin:0}
.mj-relay .mj-filters{display:flex;flex-wrap:wrap;align-items:end;gap:10px 14px;margin-top:14px}
.mj-relay .mj-filters label{margin:0}
.mj-relay .mj-filter-search{flex:1 1 260px;max-width:420px}
.mj-relay .mj-filter-count{margin:0;color:#526476}
.mj-relay .mj-row[hidden],.mj-relay .mj-no-results[hidden]{display:none}
.mj-relay .mj-status{margin:12px 0;padding:9px 12px;background:#edf5fe;border-left:3px solid #3572b3}
.mj-relay .mj-grid{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr) minmax(0,1.2fr) minmax(0,1fr);align-items:center;gap:10px}
.mj-relay .mj-grid>span{min-width:0;overflow-wrap:anywhere}
.mj-relay .mj-columns{margin-top:14px;background:#eef2f7;font-weight:600;padding:10px 14px;border-radius:5px}
.mj-relay .mj-row{border-bottom:1px solid #dce3ed}
.mj-relay .mj-row>summary{list-style:none;padding:12px 14px}
.mj-relay .mj-row>summary::-webkit-details-marker{display:none}
.mj-relay .mj-row>summary:hover,.mj-relay .mj-row[open]>summary{background:#f1f6fc}
.mj-relay .mj-row-suspended>summary,
.mj-relay .mj-row-suspended>summary:hover,
.mj-relay .mj-row-suspended[open]>summary{background:#fff2df;box-shadow:inset 3px 0 #a65b14}
.mj-relay .mj-suspended-badge{display:inline-block;margin-left:8px;padding:2px 7px;border-radius:4px;background:#ffe1b5;color:#65350c;font-size:.85em}
.mj-relay .mj-mailbox-alert,.mj-relay .mj-mailbox-note{display:inline-block;margin-left:8px;padding:2px 7px;border-radius:4px;font-size:.85em}
.mj-relay .mj-mailbox-alert{background:#fce8e6;color:#9f2820}
.mj-relay .mj-mailbox-note{background:#edf0f4;color:#36475b}
.mj-relay .mj-domain{font-weight:600}
.mj-relay .mj-domain::before{content:'▸';margin-right:8px;color:#426486}
.mj-relay .mj-row[open] .mj-domain::before{content:'▾'}
.mj-relay .mj-route{justify-self:start;border-radius:20px;padding:3px 8px;background:#edf0f4}
.mj-relay .mj-route-enabled{background:#e1f3ea;color:#165a3b}
.mj-relay .mj-panel{position:relative;padding:14px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;background:#f7f9fc}
.mj-relay .mj-panel>section{padding:14px;border:1px solid #dce3ed;border-radius:6px;background:white;min-width:0}
.mj-relay .mj-panel>.mj-status{grid-column:1/-1;margin:0}
.mj-relay .mj-steps{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:8px 18px;list-style:none;padding:0;margin:0}
.mj-relay .mj-steps li{padding:4px 8px;color:#526476}
.mj-relay .mj-steps .mj-done{color:#165a3b}
.mj-relay .mj-steps [aria-current="step"]{background:#e4effc;color:#183f70;border-radius:4px;font-weight:600}
.mj-relay .mj-panel>.mj-stage-wide{grid-column:1/-1}
.mj-relay .mj-dns-checks{list-style:none;padding:0;margin:10px 0}
.mj-relay .mj-dns-checks li{display:flex;align-items:center;gap:8px;margin:7px 0}
.mj-relay .mj-check{display:inline-grid;place-items:center;flex:0 0 20px;height:20px;border:1px solid;border-radius:4px;font-weight:700}
.mj-relay .mj-check-pass{background:#e1f3ea;color:#165a3b}
.mj-relay .mj-check-fail{background:#fce8e6;color:#9f2820}
.mj-relay .mj-loader{position:absolute;inset:0;z-index:1;display:grid;place-items:center;background:#f7f9fce8}
.mj-relay .mj-loader>span{display:flex;gap:10px;align-items:center;padding:12px 16px;background:white;color:#183f70;border:1px solid #d7dfe9;border-radius:6px}
.mj-relay .mj-spinner{width:18px;height:18px;border:2px solid #a7c2e2;border-top-color:#174ea6;border-radius:50%;animation:mj-spin .7s linear infinite}
@keyframes mj-spin{to{transform:rotate(360deg)}}
@media(prefers-reduced-motion:reduce){.mj-relay .mj-spinner{animation:none}}
.mj-relay .mj-panel h3{font-size:16px;margin-bottom:8px}
.mj-relay .mj-records{margin-top:12px}
.mj-relay .mj-records dl{display:grid;grid-template-columns:minmax(110px,1fr) minmax(0,2fr);gap:6px 12px;margin:10px 0 0}
.mj-relay .mj-records dd{margin:0;overflow-wrap:anywhere;white-space:pre-wrap}
.mj-relay .mj-field{display:none}
.mj-relay .mj-credentials{margin-top:12px}
.mj-relay .mj-credentials label{margin:0}
@media(max-width:700px){
  .mj-relay .mj-columns{display:none}
  .mj-relay .mj-grid{grid-template-columns:1fr 1fr}
  .mj-relay .mj-panel{grid-template-columns:1fr}
  .mj-relay .mj-field{display:inline;font-weight:600}
}
</style>
<div class="mj-relay">
<h1>Mailjet Relay</h1>
<?php if ($message !== '' && $activeDomain === ''): ?><p class="mj-status" role="status"><?= h($message) ?></p><?php endif; ?>
<?php if (!$installed): ?><p class="mj-status" role="status">Mailjet routing is not installed in Exim.</p><?php endif; ?>
<details class="mj-card"<?= $credentialsSaved ? '' : ' open' ?>>
<summary><strong>Credentials</strong> · <?= $credentialsSaved ? 'Saved' : 'Set up Mailjet credentials' ?></summary>
<form class="mj-actions mj-credentials" method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<label>API key <input type="text" name="key" required spellcheck="false"></label>
<label>API secret <input type="password" name="secret" required autocomplete="new-password"></label>
<button class="btn btn-primary" name="action" value="save">Test and save</button>
</form>
</details>
<section class="mj-card" aria-labelledby="mj-domain-heading">
<div class="mj-toolbar">
<h2 id="mj-domain-heading">Domains</h2>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<button class="btn btn-default" name="action" value="refresh">Refresh Mailjet status</button>
</form>
</div>
<div class="mj-filters" aria-label="Domain search and filters">
<label class="mj-filter-search" for="mj-search">Search domains or accounts
<input class="form-control" id="mj-search" type="search" placeholder="e.g. example.com" autocomplete="off"></label>
<label for="mj-filter">Status
<select class="form-control" id="mj-filter">
<option value="">All domains</option>
<option value="mailjet">Routing through Mailjet</option>
<option value="smtp2go">SMTP2GO route</option>
<option value="route-issue">Mailjet routing needs attention</option>
<option value="suspended">Suspended</option>
<option value="no-mailboxes">No active mailboxes</option>
<option value="external-mail">External mail</option>
</select></label>
<button class="btn btn-default" type="button" id="mj-clear-filters">Clear</button>
<p class="mj-filter-count" role="status" id="mj-filter-count"></p>
</div>
<div class="mj-grid mj-columns" aria-hidden="true"><span>Domain</span><span>Account</span><span>Outbound route</span><span>Mailjet sender</span></div>
<?php }
foreach ($fragment ? [$activeDomain => $domains[$activeDomain]] : $domains as $domain => $account):
    $rowId = 'mj-domain-' . $domain;
    $suspended = preg_match('/^[a-zA-Z0-9_]+$/D', $account) && is_file('/var/cpanel/suspended/' . $account);
    $mailboxes = mailboxStatus($domain, $account, $suspended, isset($localDomains[$domain]));
    $isActive = $activeDomain === $domain;
    $rowDetail = $isActive ? $detail : [];
    $rowProvider = $isActive ? $provider : [];
    $isCloudflare = ($rowProvider['provider'] ?? '') === 'Cloudflare';
    $route = currentRoute($domain, $account, $settings, $smtp2go, $installed);
    $rowActive = strtolower($rowDetail['Mailjet sender status'] ?? '') === 'active';
    $rowDnsReady = $isActive && $ownershipReady
        && ($rowDetail['SPF status'] ?? '') === 'OK' && ($rowDetail['DKIM status'] ?? '') === 'OK';
    $steps = [1 => 'Server check', 'Register domain', 'Publish DNS', 'Activate domain', 'Enable routing'];
    $registrationKnown = $isActive && $setupChecked;
    $registered = isset($senders['*@' . $domain]);
    $senderId = (string) ($senders['*@' . $domain]['ID'] ?? '');
    $stage = !$registrationKnown || ($registered && count($rowDetail) <= 1) ? 1
        : (!$registered ? 2 : (!$rowDnsReady ? 3 : (!$rowActive ? 4 : 5)));
    $complete = $stage === 5 && $route === 'Mailjet';
    $filters = array_filter([
        $route === 'Mailjet' ? 'mailjet' : '',
        str_starts_with($route, 'SMTP2GO') ? 'smtp2go' : '',
        isset($settings[$domain]) && $route !== 'Mailjet' ? 'route-issue' : '',
        $suspended ? 'suspended' : '',
        $mailboxes === 'No active mailboxes' ? 'no-mailboxes' : '',
        $mailboxes === 'External mail' ? 'external-mail' : '',
    ]);


?>
<details class="mj-row<?= $suspended ? ' mj-row-suspended' : '' ?>" id="<?= h($rowId) ?>"
data-search="<?= h($domain . ' ' . $account) ?>" data-filters="<?= h(implode(' ', $filters)) ?>"<?= $isActive ? ' open' : '' ?>>
<summary class="mj-grid">
<span class="mj-domain"><?= h($domain) ?><?php if ($suspended): ?><span class="mj-suspended-badge">Suspended</span><?php endif; ?>
<?php if ($mailboxes !== ''): ?><span class="<?= $mailboxes === 'No active mailboxes' ? 'mj-mailbox-alert' : 'mj-mailbox-note' ?>"><?= h($mailboxes) ?></span><?php endif; ?></span>
<span><span class="mj-field">Account </span><?= h($account) ?></span>
<span class="mj-route<?= $route === 'Mailjet' ? ' mj-route-enabled' : '' ?>"><span class="mj-field">Route </span><?= h($route) ?></span>
<span><span class="mj-field">Sender </span><?= h((string) ($senders['*@' . $domain]['Status'] ?? ($senders ? 'Unlisted' : '—'))) ?></span>
</summary>
<div class="mj-panel">
<?php if ($isActive && $message !== ''): ?><p class="mj-status" role="status"><?= h($message) ?></p><?php endif; ?>
<ol class="mj-steps" aria-label="Setup progress">
<?php foreach ($steps as $number => $label): ?>
<li<?= $number < $stage || $complete ? ' class="mj-done"' : '' ?><?= $number === $stage && !$complete ? ' aria-current="step"' : '' ?>>
<?= $number < $stage || $complete ? '✓' : $number . '.' ?> <?= h($label) ?>
</li>
<?php endforeach; ?>
</ol>
<section class="mj-stage<?= count($rowDetail) > 1 ? '' : ' mj-stage-wide' ?>">
<h3><?= $complete ? 'Mailjet routing is active' : h($steps[$stage]) ?></h3>
<?php if ($stage === 1): ?>
<p>Check Exim, the saved Mailjet credentials, and the current domain registration.</p>
<?php elseif ($stage === 2): ?>
<p>Exim and Mailjet are ready. Add this domain as a sending domain.</p>
<?php elseif ($stage === 3): ?>
<p>Publish the ownership TXT, SPF, and DKIM records at <?= $rowProvider['zone'] !== '' ? h($rowProvider['zone']) . ' (' . h($rowProvider['provider']) . ')' : 'your DNS provider' ?>. Keep your existing authorized senders in a single SPF record.</p>
<?php elseif ($stage === 4): ?>
<p>The ownership TXT record is visible, and Mailjet reports SPF and DKIM are valid.</p>
<?php elseif (!$complete): ?>
<p>The domain is active in Mailjet and DNS checks passed. Enable the outbound route to finish setup.</p>
<?php endif; ?>
<div class="mj-actions">
<?php if ($stage === 3 && $isCloudflare): ?>
<?php if (ctype_digit($senderId)): ?>
<a class="btn btn-default" data-mj-dns-popup href="https://app.mailjet.com/account/sender/validate-domain?domain=<?= h($senderId) ?>" target="_blank" rel="noopener noreferrer">Open Mailjet automatic DNS setup</a>
<?php endif; ?>
<a href="https://dash.cloudflare.com/" target="_blank" rel="noopener noreferrer">Open Cloudflare</a>
<?php endif; ?>
<form method="post" action="#<?= h($rowId) ?>">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="domain" value="<?= h($domain) ?>">
<?php if ($stage === 1): ?>
<button class="btn btn-primary" name="action" value="provider">Check setup status</button>
<?php elseif ($stage === 2): ?>
<button class="btn btn-primary" name="action" value="register">Add domain to Mailjet</button>
<?php elseif ($stage === 3): ?>
<button class="btn btn-primary" name="action" value="check">Check DNS</button>
<?php elseif ($stage === 4): ?>
<button class="btn btn-primary" name="action" value="activate">Activate in Mailjet</button>
<?php elseif (!$complete && !isset($settings[$domain])): ?>
<button class="btn btn-primary" name="action" value="enable">Enable Mailjet routing</button>
<?php else: ?>
<button class="btn btn-default" name="action" value="check">Recheck DNS and routing</button>
<?php endif; ?>
<?php if (isset($settings[$domain])): ?>
<button class="btn btn-default" name="action" value="disable">Disable Mailjet</button>
<?php endif; ?>
</form>
</div>
<?php if ($complete): ?>
<form class="mj-actions mj-credentials" method="post" action="#<?= h($rowId) ?>">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="domain" value="<?= h($domain) ?>">
<label>Test recipient <input type="email" name="recipient" required maxlength="254" placeholder="you@example.com"></label>
<button class="btn btn-primary" name="action" value="test_email">Send test email</button>
</form>
<p>From <code>postmaster@<?= h($domain) ?></code></p>
<?php endif; ?>
</section>
<?php if (count($rowDetail) > 1): ?>
<section class="mj-dns-results">
<h3>DNS records and verification results</h3>
<ul class="mj-dns-checks">
<?php foreach (['SPF', 'DKIM', 'DMARC'] as $record):
    $status = $rowDetail[$record . ' status'];
    $passed = $record === 'DMARC' ? str_starts_with($status, 'Published') : $status === 'OK';
?>
<li><span aria-hidden="true" class="mj-check <?= $passed ? 'mj-check-pass' : 'mj-check-fail' ?>"><?= $passed ? '✓' : '×' ?></span>
<strong><?= h($record) ?></strong><span><?= h($status) ?></span></li>
<?php endforeach; ?>
</ul>
<?php if ($rowDetail['DMARC status'] === 'No domain record found'): ?>
<?php
$dmarcName = $rowDetail['DMARC name'];
$zoneSuffix = '.' . ($rowProvider['zone'] ?? '');
if ($isCloudflare && str_ends_with(strtolower($dmarcName), strtolower($zoneSuffix))) {
    $dmarcName = substr($dmarcName, 0, -strlen($zoneSuffix));
}
?>
<div class="mj-records">
<h4>Add the recommended DMARC record</h4>
<p>Mailjet recommends starting in monitoring mode. Publish this TXT record<?= $isCloudflare ? ' in the Cloudflare zone <strong>' . h($rowProvider['zone']) . '</strong>' : ' at your authoritative DNS provider' ?>, then run the DNS check again.</p>
<dl>
<dt>Type</dt><dd>TXT</dd>
<dt>Name</dt><dd><code><?= h($dmarcName) ?></code></dd>
<dt>Content</dt><dd><code><?= h(DMARC_STARTER_POLICY) ?></code></dd>
</dl>
<?php if ($isCloudflare): ?>
<p><a class="btn btn-default" href="https://dash.cloudflare.com/" target="_blank" rel="noopener noreferrer">Open Cloudflare DNS</a></p>
<?php endif; ?>
</div>
<?php endif; ?>
<div class="mj-records">
<?php if (strtolower($rowDetail['Mailjet sender status']) !== 'active' && $rowDetail['Ownership TXT name'] !== '' && $rowDetail['Ownership TXT value'] !== ''): ?>
<?php if ($isCloudflare): ?>
<?php
$zone = $rowProvider['zone'];
$ownerName = rtrim($rowDetail['Ownership TXT name'], '.');
$suffix = '.' . $zone;
$cloudflareName = str_ends_with(strtolower($ownerName), strtolower($suffix))
    ? substr($ownerName, 0, -strlen($suffix))
    : $ownerName;
?>
<p>In <strong>Cloudflare → <?= h($zone) ?> → DNS → Records</strong>, add or correct the ownership TXT record. Enter <code><?= h($cloudflareName) ?></code> in <strong>Name</strong> and the ownership TXT value below in <strong>Content</strong>. Save it, then click <strong>Check DNS</strong>.</p>
<?php else: ?>
<p>Publish the ownership TXT record below at your DNS provider, then click <strong>Check DNS</strong>.</p>
<?php endif; ?>
<?php endif; ?>
<dl>
<?php foreach (array_diff_key($rowDetail, array_fill_keys(['Domain', 'SPF status', 'DKIM status', 'DMARC status'], true)) as $label => $value): ?>
<dt><?= h($label) ?></dt><dd><?= $value !== '' ? h($value) : '—' ?></dd>
<?php endforeach; ?>
</dl>
</div>
</section>
<?php endif; ?>
</div>
</details>
<?php endforeach;
if ($fragment) {
    return;
}
?>
<p class="mj-no-results" id="mj-no-results" hidden>No domains match your search and filter.</p>
</section>
</div>
<script>
const mailjetRelay = document.querySelector('.mj-relay');
const domainSearch = document.getElementById('mj-search');
const domainFilter = document.getElementById('mj-filter');
const domainCount = document.getElementById('mj-filter-count');
const noDomains = document.getElementById('mj-no-results');
const domainRows = Array.from(mailjetRelay.querySelectorAll('.mj-row'));

function filterDomains() {
    const query = domainSearch.value.trim().toLowerCase();
    const status = domainFilter.value;
    let visible = 0;
    for (const row of domainRows) {
        const matches = row.dataset.search.toLowerCase().includes(query)
            && (!status || row.dataset.filters.split(' ').includes(status));
        row.hidden = !matches;
        if (matches) visible++;
    }
    domainCount.textContent = `${visible} of ${domainRows.length} domains`;
    noDomains.hidden = visible !== 0;
}
domainSearch.addEventListener('input', filterDomains);
domainFilter.addEventListener('change', filterDomains);
document.getElementById('mj-clear-filters').addEventListener('click', () => {
    domainSearch.value = '';
    domainFilter.value = '';
    filterDomains();
    domainSearch.focus({ preventScroll: true });
});
filterDomains();

mailjetRelay.addEventListener('click', (event) => {
    const link = event.target.closest('[data-mj-dns-popup]');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

    const popup = window.open('about:blank', '_blank', 'popup,width=860,height=760');
    event.preventDefault();
    if (!popup || popup.closed) {
        window.location.assign(link.href);
        return;
    }

    popup.opener = null;
    popup.location.replace(link.href);
});
mailjetRelay.addEventListener('submit', async (event) => {
    const button = event.submitter;
    const form = event.target;
    const row = form.closest('.mj-row');
    if (!row || !button || button.name !== 'action') return;

    event.preventDefault();
    const panel = row.querySelector('.mj-panel');
    if (panel.getAttribute('aria-busy') === 'true') return;
    const data = new URLSearchParams(new FormData(form));
    data.set('mailjet_fragment', '1');
    data.set(button.name, button.value);
    const loader = document.createElement('div');
    loader.className = 'mj-loader';
    loader.setAttribute('role', 'status');
    loader.innerHTML = '<span><i class="mj-spinner" aria-hidden="true"></i></span>';
    const progress = {
        provider: 'Checking setup…',
        register: 'Adding domain to Mailjet…',
        records: 'Loading DNS records…',
        check: 'Checking DNS…',
        activate: 'Activating domain…',
        enable: 'Enabling Mailjet routing…',
        disable: 'Disabling Mailjet routing…',
        test_email: 'Submitting test email to Exim…'
    };
    loader.firstElementChild.append(progress[button.value] || 'Updating domain…');
    panel.append(loader);
    panel.setAttribute('aria-busy', 'true');
    const controls = Array.from(panel.querySelectorAll('button:not(:disabled)'));
    controls.forEach(control => { control.disabled = true; });
    try {
        const url = new URL(window.location.href);
        url.hash = '';
        const response = await fetch(url, { method: 'POST', body: data, credentials: 'same-origin' });
        if (!response.ok) throw new Error(response.status === 403 ? 'Your WHM session needs refreshing.' : 'The request failed.');
        const fragment = document.createElement('template');
        fragment.innerHTML = await response.text();
        const updatedRow = fragment.content.firstElementChild;
        if (updatedRow?.id !== row.id) throw new Error('WHM did not return the domain status. Refresh the page and try again.');
        if (!updatedRow || !updatedRow.open) throw new Error('No setup status returned.');
        const updatedPanel = updatedRow.querySelector('.mj-panel');
        if (!updatedPanel) throw new Error('No setup results returned.');
        panel.replaceWith(updatedPanel);
        const updatedSummary = updatedRow.querySelector('summary');
        row.querySelector('summary').replaceWith(updatedSummary);
        row.dataset.filters = updatedRow.dataset.filters;
        filterDomains();
        const focusTarget = row.hidden ? domainFilter : (updatedPanel.querySelector('.btn-primary') || updatedSummary);
        focusTarget.focus({ preventScroll: true });
    } catch (error) {
        let status = panel.querySelector('.mj-status');
        if (!status) {
            status = document.createElement('p');
            status.className = 'mj-status';
            status.setAttribute('role', 'status');
            panel.prepend(status);
        }
        status.textContent = error instanceof TypeError ? 'Could not connect to WHM. Try again.' : error.message;
    } finally {
        loader.remove();
        panel.removeAttribute('aria-busy');
        controls.forEach(control => { control.disabled = false; });
    }
});
</script>
<?php WHM::footer(); ?>
