<?php
/**
 * Standalone unit check for per-participant raw-audio ticket payload & sealing contract.
 * Run: php wp-content/plugins/aquest/tools/test-cast-audio-ticket.php
 */
declare(strict_types=1);

$secret = 'test-only-ephemeral-secret-not-prod';
$key    = hash('sha256', $secret, true);

function seal_test(array $payload, string $key): string {
	$iv  = random_bytes(12);
	$tag = '';
	$ct  = openssl_encrypt(json_encode($payload, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
	return rtrim(strtr(base64_encode($iv . $tag . $ct), '+/', '-_'), '=');
}

function open_test(string $token, string $key): ?array {
	$raw = base64_decode(strtr($token, '-_', '+/'), true);
	if ($raw === false || strlen($raw) < 29) return null;
	$pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
	return $pt === false ? null : json_decode($pt, true);
}

$now = time();
$payload = ['r' => 42, 'uid' => 7, 'role' => 'guest', 'e' => $now + 300, 'kind' => 'raw-audio'];
$tok = seal_test($payload, $key);
$out = open_test($tok, $key);

if ($out !== $payload) {
	fwrite(STDERR, "FAIL: ticket round-trip mismatch\n");
	exit(1);
}
$wrongKey = hash('sha256', 'wrong-secret', true);
if (open_test($tok, $wrongKey) !== null) {
	fwrite(STDERR, "FAIL: wrong secret must fail authentication\n");
	exit(1);
}
echo "PASS: cast audio ticket seal/open contract (r, uid, role, e, kind=raw-audio)\n";
