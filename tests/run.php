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

// A bug report must not carry the credentials of a token exchange.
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
$assert($redactor->url('https://example.test/feed?access_token=abc&page=2') === 'https://example.test/feed?access_token=[redacted]&page=2', 'access_token in a query string is redacted.');
$assert(
    $redactor->redact(['message' => 'see https://example.test/?code=1&token=T and "https://u:P@example.test/b#refresh_token=R".'])
        === ['message' => 'see https://example.test/?code=1&token=[redacted] and "https://[redacted]@example.test/b#refresh_token=[redacted]".'],
    'URLs inside text are redacted, and the text around them stays.',
);
$assert($redactor->text('no url, token=T') === 'no url, token=T', 'Text without a URL stays.');
$assert($redactor->text('xhttps://example.test/?token=T') === 'xhttps://example.test/?token=[redacted]', 'A scheme glued to a word still starts at the scheme name.');
echo "PASS URL user information, query and fragment redaction\n";

$custom = new Redactor(['pin', 'X-Tenant']);
$assert($custom->isSensitive('userPin') && $custom->isSensitive('x_tenant_id') && $custom->isSensitive('password'), 'Extra keys add to the defaults.');
$assert(!(new Redactor())->isSensitive('userPin'), 'Extra keys belong to their instance.');
$tools = new DevTools(32, $custom);
$tools->event('checkout', ['pin' => '1234', 'amount' => 10]);
$assert(!str_contains($tools->exportJson(), '1234'), 'DevTools uses the configured redactor.');
$only = new Redactor(['pin'], replaceDefaults: true);
$assert($only->isSensitive('userPin') && !$only->isSensitive('password'), 'replaceDefaults matches only the given keys.');
echo "PASS application keys extend the defaults\n";

// Names seen in real exports that an exact-name list let through.
$redactor = new Redactor();
$payload = ['access_token' => 'S1', 'refresh_token' => 'S2', 'x-api-key' => 'S3', 'api-key' => 'S4', 'apiKey' => 'S5', 'bearer' => 'S6', 'page' => 2];
$client = new class () {
    public string $apiToken = 'S7';
    public string $baseUrl = 'https://api.example.test/v1?access_token=S8&page=2';
};
$tools = new DevTools(32);
$tools->snapshot('client', ['payload' => $payload, 'client' => $client]);
$tools->error(new RuntimeException('cURL error 28: timeout for https://api.example.test/feed?access_token=S9&page=2'));
$request = $tools->network('get', 'https://api.example.test/feed?access_token=S10&page=2');
$request->fail('Could not resolve https://api.example.test/feed?refresh_token=S11');
$json = $tools->exportJson();
for ($secret = 1; $secret <= 11; $secret++) {
    $assert(preg_match('/"S'.$secret.'\b|=S'.$secret.'\b/', $json) !== 1, 'S'.$secret.' must not reach the export: '.$json);
}
$assert(str_contains($json, 'feed?access_token=[redacted]&page=2') && str_contains($json, '"page":2'), 'What is not sensitive stays.');
$assert(str_contains($json, 'cURL error 28: timeout for https://'), 'An exception message keeps its text.');
echo "PASS credentials under common names, in objects and in messages\n";

// A network transaction takes its id when it starts and is recorded when it
// finishes: records made meanwhile must not break the export or the replay.
$tools = new DevTools(32);
$first = $tools->event('before');
$slow = $tools->network('get', 'https://api.example.test/slow');
$fast = $tools->network('get', 'https://api.example.test/fast');
$between = $tools->event('meanwhile');
$fast->complete(200);
$slow->complete(200);
$after = $tools->event('after');
$ids = array_map(static fn (array $row): int => $row['id'], $tools->timeline());
$assert($ids === [$first, $slow->id, $fast->id, $between, $after], 'The timeline is ordered by id: '.implode(',', $ids));
$recording = TimelineRecording::fromJson($tools->exportJson());
$assert(count($recording->timeline) === 5, 'An overlapping transaction exports and imports.');
$seen = [];
$tools->replay()->replay(static function (array $row) use (&$seen): void {
    $seen[] = $row['id'];
});
$assert($seen === $ids, 'An overlapping transaction replays in order.');
$tools->replay()->seekToId($slow->id);
// Under pressure the oldest records go first, wherever a late row was inserted.
$tools = new DevTools(32);
$late = $tools->network('get', 'https://api.example.test/late');
for ($index = 0; $index < 32; $index++) {
    $tools->event('tick', $index);
}
$late->complete(200);
$assert(count($tools->timeline()) === 32 && $tools->metrics()['dropped'] === 1 && $tools->metrics()['network'] === 0, 'A finished transaction older than every kept record is dropped.');
$tools->exportJson();
echo "PASS overlapping network transactions keep the timeline valid\n";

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

// A body passed as the raw string of a login is decoded by its Content-Type.
$tools = new DevTools(32);
$login = $tools->network('POST', 'https://auth.example.test/oauth/token', ['Content-Type' => 'application/x-www-form-urlencoded'], 'grant_type=password&username=u&password=B1&redirect_uri=https%3A%2F%2Fapp.example.test%2Fcb%3Faccess_token%3DB6%26page%3D2');
$login->complete(200, ['content-type' => 'application/json; charset=UTF-8'], '{"access_token":"B2","refresh_token":"B3","token_type":"Bearer","expires_in":3600,"scope":"a/b ü"}');
$api = $tools->network('POST', 'https://api.example.test/v1', ['Content-Type' => ['application/vnd.api+json']], '{"data":{"attributes":{"apiKey":"B4","name":"n"}}}');
$api->complete(201, ['Content-Type' => 'application/json'], '{"password": B5');
$plain = $tools->network('POST', 'https://api.example.test/v2', ['Content-Type' => 'text/plain'], 'password=B7');
$plain->complete(200, ['Content-Type' => 'application/json'], "{ \"ok\" : true,\n  \"path\": \"https:\\/\\/example.test\\/x\" }");
$json = $tools->exportJson();
foreach (['B1', 'B2', 'B3', 'B4', 'B6'] as $secret) {
    $assert(!str_contains($json, $secret), $secret.' must not reach the export: '.$json);
}
$rows = $tools->timeline();
$assert(
    $at($rows, 0, 'data', 'request', 'body') === 'grant_type=password&username=u&password=[redacted]&redirect_uri=https%3A%2F%2Fapp.example.test%2Fcb%3Faccess_token%3D[redacted]%26page%3D2',
    'A form body keeps its format, its other fields and the URL in a field without the token.',
);
$assert(
    $at($rows, 0, 'data', 'response', 'body') === '{"access_token":"[redacted]","refresh_token":"[redacted]","token_type":"[redacted]","expires_in":3600,"scope":"a/b ü"}',
    'A JSON body is serialized again with its sensitive fields redacted and the others intact.',
);
$assert($at($rows, 1, 'data', 'request', 'body') === '{"data":{"attributes":{"apiKey":"[redacted]","name":"n"}}}', 'A +json media type, given as a header list, is decoded too.');
$assert($at($rows, 1, 'data', 'response', 'body') === '{"password": B5', 'A body that does not decode stays as it was.');
$assert($at($rows, 2, 'data', 'request', 'body') === 'password=B7', 'A body of another type is only scanned for URLs.');
$assert($at($rows, 2, 'data', 'response', 'body') === "{ \"ok\" : true,\n  \"path\": \"https:\\/\\/example.test\\/x\" }", 'A JSON body with nothing to hide stays byte for byte.');
$redactor = new Redactor();
$assert($redactor->body(['password' => 'x'], ['Content-Type' => 'application/json']) === ['password' => 'x'], 'body() leaves arrays to redact().');
$assert($redactor->body('{"a":[{"secret":"s"}],"n":1.0,"big":12345678901234567890}', ['CONTENT-TYPE' => 'application/problem+json']) === '{"a":[{"secret":"[redacted]"}],"n":1.0,"big":"12345678901234567890"}', 'Nested fields are redacted and numbers keep their value.');
echo "PASS string bodies are redacted by their Content-Type\n";

echo "9 tests, 0 failures\n";
