<?php

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Pam\\Native\\DevTools\\';
    if (str_starts_with($class, $prefix)) {
        require $root.'/src/'.substr($class, strlen($prefix)).'.php';
    }
});

use Pam\Native\DevTools\DevTools;
use Pam\Native\DevTools\Redactor;
use Pam\Native\DevTools\TimelineRecording;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$tools = new DevTools(32);
$snapshot = $tools->snapshot('auth', ['token' => 'secret', 'user' => 1]);
$tools->mutation('auth', ['user' => 1], ['user' => 2]);
$tools->frame('home', ['refreshRateHz' => 120, 'frameMs' => 7.2, 'missed' => false]);
$tools->mark('start');
$tools->measure('boot', 'start');
$network = $tools->network('get', 'https://example.test', ['authorization' => 'Bearer x']);
$network->complete(200, body: ['ok' => true]);

$json = $tools->exportJson();
$assert(!str_contains($json, 'secret') && !str_contains($json, 'Bearer x'), 'Exports must redact secrets.');
$recording = TimelineRecording::fromJson($json);
$assert($recording->toJson() === $json, 'Timeline export and import must be byte-stable.');

$seen = [];
$replay = $tools->replay();
$assert($replay->replay(static function (array $row) use (&$seen): void {
    $seen[] = $row['kind'];
}) === 5, 'Replay must visit every record exactly once.');
$replay->seekToId($snapshot);
$state = $replay->latestSnapshot('auth');
$assert(is_array($state) && ($state['user'] ?? null) === 1, 'Time travel must recover the latest snapshot at the cursor.');

for ($index = 0; $index < 40; $index++) {
    $tools->event('tick', $index);
}
$assert(count($tools->timeline()) === 32 && $tools->metrics()['dropped'] === 13, 'Timeline capacity must remain bounded.');

echo "PASS temporal replay, redaction, frames, mutations and bounds\n";

// A bug report must not carry the credentials of a token exchange (push-in/pam-team#1253).
// Production php.ini (and setup-php) sets exception_string_param_max_len=0, which hides
// arguments anyway; PAM keeps 15 characters, so the test does too.
ini_set('zend.exception_ignore_args', '0');
ini_set('zend.exception_string_param_max_len', '15');
$login = static function (string $user, string $password): never {
    throw new RuntimeException('Login failed for '.$user);
};
$tools = new DevTools(32);
$exchange = $tools->network('post', 'https://api.example.test/oauth/token?client_secret=CS-123&access_token=AT-456&page=2', [
    'Authorization' => 'Bearer AUTH-1',
    'X-Api-Key' => 'K-789',
    'Proxy-Authorization' => 'Basic P',
    'Accept' => 'application/json',
], ['password' => 'PW-1', 'client_secret' => 'CS-123', 'grant_type' => 'refresh_token']);
$exchange->complete(200, ['Location' => 'https://user:PW-2@app.example.test/done#access_token=AT-456&state=xyz'], [
    'access_token' => 'AT-456',
    'refresh_token' => 'RT-000',
    'id_token' => 'IDT',
    'expires_in' => 3600,
]);
try {
    $login('alice', 'hunter2-secret');
} catch (RuntimeException $error) {
    $tools->error($error);
}
$json = $tools->exportJson();
foreach (['CS-123', 'AT-456', 'K-789', 'Basic P', 'RT-000', 'IDT', 'hunter2', 'AUTH-1', 'PW-1', 'PW-2', 'user:'] as $secret) {
    $assert(!str_contains($json, $secret), 'The export must not contain '.$secret.'.');
}
$at = static function (mixed $value, string|int ...$path): mixed {
    foreach ($path as $key) {
        $value = is_array($value) ? ($value[$key] ?? null) : null;
    }
    return $value;
};
$rows = $tools->timeline();
$assert(
    $at($rows, 0, 'data', 'url') === 'https://api.example.test/oauth/token?client_secret=[redacted]&access_token=[redacted]&page=2',
    'Sensitive query values are redacted, the scheme, host, path and other parameters stay.',
);
$assert($at($rows, 0, 'data', 'request', 'headers', 'Accept') === 'application/json', 'Headers that are not sensitive stay.');
$assert($at($rows, 0, 'data', 'request', 'body', 'grant_type') === 'refresh_token', 'Values are not inspected, only keys.');
$assert($at($rows, 0, 'data', 'response', 'body', 'expires_in') === 3600, 'Non-sensitive response fields stay.');
$assert(
    $at($rows, 0, 'data', 'response', 'headers', 'Location') === 'https://[redacted]@app.example.test/done#access_token=[redacted]&state=xyz',
    'URL user information and sensitive fragment parameters are redacted in any string value.',
);
$trace = $at($rows, 1, 'data', 'trace');
if (!is_string($trace)) {
    throw new RuntimeException('The error record keeps a trace.');
}
$assert(str_contains($trace, '{closure') && str_contains($trace, __FILE__.'('), 'The trace keeps its frames.');
$assert(!str_contains($trace, 'alice'), 'The trace carries no call arguments.');
echo "PASS credentials of a token exchange stay out of the export\n";

$redactor = new Redactor();
foreach (['access_token', 'refreshToken', 'X-Api-Key', 'apiKey', 'api-key', 'client_secret', 'Proxy-Authorization', 'X-Auth-Token', 'X-CSRF-Token', 'passwd', 'PHPSESSID', 'Set-Cookie', 'private_key', 'aws.secretAccessKey', 'X-Hub-Signature-256', 'mysql_pwd', 'credentials'] as $key) {
    $assert($redactor->isSensitive($key), $key.' must be sensitive.');
}
foreach (['user', 'email', 'grant_type', 'expires_in', 'url', 'Accept', 'Content-Type', 'state'] as $key) {
    $assert(!$redactor->isSensitive($key), $key.' must not be sensitive.');
}
// Substring matching over-redacts a few harmless keys; the README documents it.
$assert($redactor->isSensitive('author') && $redactor->isSensitive('tokenizer'), 'Accepted false positives must stay documented.');
$assert($redactor->redact([0 => 'token', 'list' => ['secret']]) === [0 => 'token', 'list' => ['secret']], 'Integer keys and values are never redacted.');
echo "PASS normalized substring key matching\n";

$assert($redactor->url('https://example.test/a/b?x=1&token=T&y') === 'https://example.test/a/b?x=1&token=[redacted]&y', 'Bare parameters stay.');
$assert($redactor->url('https://example.test/?access%5Ftoken=T&api+key=K') === 'https://example.test/?access%5Ftoken=[redacted]&api+key=[redacted]', 'Encoded parameter names are decoded before matching.');
$assert($redactor->url('https://example.test/?api%5Fkey=K&pass%77ord=P') === 'https://example.test/?api%5Fkey=[redacted]&pass%77ord=[redacted]', 'Names only sensitive once decoded are redacted.');
$assert($redactor->url('https://user@example.test:8443/p') === 'https://[redacted]@example.test:8443/p', 'User information without a password is redacted too.');
$assert($redactor->url('https://example.test/token/abc') === 'https://example.test/token/abc', 'The path stays.');
$assert($redactor->url('not a url ?token=T') === 'not a url ?token=T', 'A string that is not an absolute URL stays.');
$assert($redactor->redact(['message' => 'see https://example.test/?code=1&token=T']) === ['message' => 'see https://example.test/?code=1&token=T'], 'Only strings that are URLs are rewritten.');
echo "PASS URL user information, query and fragment redaction\n";

$custom = new Redactor(['pin', 'X-Tenant']);
$assert($custom->isSensitive('userPin') && $custom->isSensitive('x_tenant_id') && $custom->isSensitive('password'), 'Extra keys add to the defaults.');
$assert(!(new Redactor())->isSensitive('userPin'), 'Extra keys belong to their instance.');
$tools = new DevTools(32, $custom);
$tools->event('checkout', ['pin' => '1234', 'amount' => 10]);
$assert(!str_contains($tools->exportJson(), '1234'), 'DevTools uses the configured redactor.');
echo "PASS application keys extend the defaults\n";

// A record name with a final line feed or DEL would forge a line in a log.
$tools = new DevTools(32);
foreach (["x\n", "x\x7f", "a\tb", "x\r", '', str_repeat('n', 161)] as $name) {
    try {
        $tools->event($name);
        $assert(false, 'DevTools accepted the record name '.json_encode($name).'.');
    } catch (InvalidArgumentException) {
    }
    $row = ['id' => 1, 'kind' => 1, 'name' => $name, 'timestampNs' => 1, 'durationMs' => 0.0, 'data' => null];
    try {
        TimelineRecording::fromJson((string) json_encode(['schemaVersion' => 2, 'metrics' => ['records' => 1, 'dropped' => 0], 'timeline' => [$row]]));
        $assert(false, 'A recording with the record name '.json_encode($name).' was imported.');
    } catch (InvalidArgumentException) {
    }
}
$tools->event('ok');
$tools->event('checkout.paid é ✓');
$tools->event(str_repeat('n', 160));
$assert(count(TimelineRecording::fromJson($tools->exportJson())->timeline) === 3, 'Names without control characters stay valid.');
echo "PASS record names refuse control characters\n";

echo "6 tests, 0 failures\n";
