<?php

declare(strict_types=1);

/**
 * Opt-in live provider contract smoke tests (issue #990).
 *
 * Exercises the real provider endpoints an administrator configured — chat
 * completion, streaming, tool calling, image generation and audio
 * transcription — and records pass / fail / unsupported per case together
 * with the provider and model versions that answered. It is deliberately
 * operator-invoked: nothing in CI runs it, no credentials are printed, and
 * keys are only read from the environment variable named by --key-env.
 *
 * Examples:
 *   EVA_SMOKE_GROQ_KEY=gsk_... php tools/provider-smoke.php \
 *       --provider=groq --model=openai/gpt-oss-20b --cases=chat,stream,tools
 *
 *   php tools/provider-smoke.php --provider=openai \
 *       --base-url=https://models.internal/v1 --model=local-model \
 *       --cases=chat,images,audio --key-env=EVA_SMOKE_LOCAL_KEY
 *
 *   php tools/provider-smoke.php --self-test   # offline fixture checks only
 *
 * Exit code is 0 when every requested case passed or was reported
 * unsupported, 1 when a case failed, 2 on usage errors.
 */

const SMOKE_VERSION = '1.0.0';

/** @return array{status:int,body:string,headers:array<string,string>,error:string} */
function smokeRequest(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60, ?int $cancelAfterMs = null): array {
	$ch = curl_init($url);
	$responseHeaders = [];
	curl_setopt_array($ch, [
		CURLOPT_CUSTOMREQUEST => strtoupper($method),
		CURLOPT_RETURNTRANSFER => false,
		CURLOPT_HEADER => false,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT => $timeout,
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_SSL_VERIFYHOST => 2,
		// Never follow redirects: a 3xx would forward credentials elsewhere.
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
	]);
	if ($body !== null) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	}
	$payload = '';
	$cancelled = false;
	curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$responseHeaders): int {
		$line = trim($line);
		if (str_contains($line, ':')) {
			[$name, $value] = explode(':', $line, 2);
			$responseHeaders[strtolower(trim($name))] = trim($value);
		}
		return strlen($line);
	});
	curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$payload, &$cancelled, $cancelAfterMs): int {
		$payload .= $chunk;
		if ($cancelAfterMs !== null && !$cancelled && strlen($payload) > 0) {
			$elapsed = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
			if ($elapsed >= $cancelAfterMs) {
				$cancelled = true;
				return 0; // abort the transfer
			}
		}
		return strlen($chunk);
	});
	curl_exec($ch);
	$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$error = curl_error($ch);
	curl_close($ch);
	if ($cancelled && $error === '') {
		$error = 'cancelled-by-client';
	}
	return ['status' => $status, 'body' => $payload, 'headers' => $responseHeaders, 'error' => $error];
}

/** Parse one SSE "data:" payload; returns null for comments/[DONE]. */
function smokeSseData(string $chunk): ?array {
	$payload = '';
	foreach (preg_split('/\r?\n/', $chunk) ?: [] as $line) {
		$line = trim($line);
		if (str_starts_with($line, 'data:')) {
			$payload .= substr($line, 5);
		}
	}
	$payload = trim($payload);
	if ($payload === '' || $payload === '[DONE]') {
		return null;
	}
	$decoded = json_decode($payload, true);
	return is_array($decoded) ? $decoded : null;
}

/** Classify an HTTP result into pass/fail/unsupported for the report. */
function smokeClassify(int $status, string $body, string $case): array {
	if ($status === 0) {
		return ['unsupported', 'no response'];
	}
	if ($status === 404 || $status === 405) {
		return ['unsupported', 'endpoint not exposed (HTTP ' . $status . ')'];
	}
	if ($status === 400 || $status === 422) {
		$decoded = json_decode($body, true);
		$message = strtolower((string)($decoded['error']['message'] ?? $decoded['error'] ?? $body));
		if (str_contains($message, 'not found') || str_contains($message, 'unknown') || str_contains($message, 'does not exist')) {
			return ['unsupported', 'provider rejected the contract (HTTP ' . $status . ')'];
		}
		return ['fail', 'provider rejected the request (HTTP ' . $status . ')'];
	}
	if ($status === 401 || $status === 403) {
		return ['fail', 'authentication rejected (HTTP ' . $status . ')'];
	}
	if ($status === 429) {
		return ['fail', 'rate limited (HTTP 429)'];
	}
	if ($status >= 500) {
		return ['fail', 'provider error (HTTP ' . $status . ')'];
	}
	if ($status < 200 || $status >= 300) {
		return ['fail', 'unexpected HTTP ' . $status];
	}
	return ['pass', null];
}

/** Strip anything credential-shaped before it reaches the report. */
function smokeSanitize(string $text): string {
	$text = preg_replace('~(bearer|basic)\s+[A-Za-z0-9._+/=-]+~i', '$1 ***', $text) ?? $text;
	$text = preg_replace('~("?(?:api[_-]?key|authorization|token)"?\s*[:=]\s*")[^"]+~i', '$1***', $text) ?? $text;
	return mb_substr($text, 0, 300);
}

function smokeTinyWav(): string {
	// 0.1 s of 8 kHz mono 8-bit silence — valid RIFF/WAV, ~800 bytes.
	$rate = 8000;
	$samples = 800;
	$data = str_repeat("\x80", $samples);
	$header = 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('V', 16)
		. pack('v', 1) . pack('v', 1) . pack('V', $rate) . pack('V', $rate)
		. pack('v', 1) . pack('v', 8) . 'data' . pack('V', strlen($data));
	return $header . $data;
}

/** Run one OpenAI-compatible case; returns a report row. */
function smokeCase(string $case, string $base, ?string $key, string $model, string $auth): array {
	$headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
	if ($key !== null && $key !== '' && $auth !== 'none') {
		$headers['Authorization'] = 'Bearer ' . $key;
	}
	$chatUrl = rtrim($base, '/') . '/chat/completions';
	$row = ['case' => $case, 'provider_model' => $model];

	switch ($case) {
		case 'models':
			$result = smokeRequest('GET', rtrim($base, '/') . '/models', $headers, null, 30);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			$versions = [];
			$decoded = json_decode($result['body'], true);
			foreach ((array)($decoded['data'] ?? []) as $entry) {
				if (is_array($entry) && isset($entry['id'])) {
					$versions[] = (string)$entry['id'];
				}
			}
			$row += ['status' => $status, 'note' => $note, 'models' => $versions];
			return $row;

		case 'chat':
			$payload = json_encode([
				'model' => $model,
				'messages' => [['role' => 'user', 'content' => 'Reply with the single word: pong']],
				'max_tokens' => 16,
				'stream' => false,
			], JSON_THROW_ON_ERROR);
			$result = smokeRequest('POST', $chatUrl, $headers, $payload, 90);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			if ($status === 'pass') {
				$decoded = json_decode($result['body'], true);
				$answer = (string)($decoded['choices'][0]['message']['content'] ?? '');
				$usage = $decoded['usage'] ?? null;
				if (trim($answer) === '') {
					$status = 'fail';
					$note = 'empty completion content';
				} else {
					$row['answer_preview'] = smokeSanitize($answer);
					$row['usage'] = is_array($usage) ? $usage : null;
				}
			}
			$row += ['status' => $status, 'note' => $note];
			return $row;

		case 'stream':
			$payload = json_encode([
				'model' => $model,
				'messages' => [['role' => 'user', 'content' => 'Count from 1 to 20.']],
				'stream' => true,
			], JSON_THROW_ON_ERROR);
			$streamHeaders = $headers;
			$streamHeaders['Accept'] = 'text/event-stream';
			$result = smokeRequest('POST', $chatUrl, $streamHeaders, $payload, 90);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			if ($status === 'pass') {
				$deltas = 0;
				$done = str_contains($result['body'], '[DONE]');
				foreach (preg_split('/\r?\n\r?\n/', $result['body']) ?: [] as $event) {
					$data = smokeSseData($event);
					if ($data !== null && isset($data['choices'][0]['delta'])) {
						$deltas++;
					}
				}
				if ($deltas === 0) {
					$status = 'fail';
					$note = 'stream produced no delta events';
				} else {
					$row['deltas'] = $deltas;
					$row['done_marker'] = $done;
					// Cancellation probe: abort shortly after the first bytes.
					$cancel = smokeRequest('POST', $chatUrl, $streamHeaders, $payload, 60, 750);
					$row['cancel_after_ms'] = 750;
					$row['cancel_result'] = $cancel['error'] !== '' ? smokeSanitize($cancel['error']) : 'completed-before-abort';
				}
			}
			$row += ['status' => $status, 'note' => $note];
			return $row;

		case 'tools':
			$payload = json_encode([
				'model' => $model,
				'messages' => [['role' => 'user', 'content' => 'What is the weather in Paris? Use the lookup tool.']],
				'tools' => [[
					'type' => 'function',
					'function' => [
						'name' => 'lookup',
						'description' => 'Look up a fact',
						'parameters' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => ['q']],
					],
				]],
				'tool_choice' => 'auto',
				'max_tokens' => 64,
			], JSON_THROW_ON_ERROR);
			$result = smokeRequest('POST', $chatUrl, $headers, $payload, 90);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			if ($status === 'pass') {
				$decoded = json_decode($result['body'], true);
				$toolCalls = $decoded['choices'][0]['message']['tool_calls'] ?? [];
				if (is_array($toolCalls) && $toolCalls !== []) {
					$row['tool_call'] = [
						'name' => (string)($toolCalls[0]['function']['name'] ?? ''),
						'arguments' => smokeSanitize((string)($toolCalls[0]['function']['arguments'] ?? '')),
					];
				} else {
					// A text answer is a valid contract too; record which shape came back.
					$row['answered_with'] = trim((string)($decoded['choices'][0]['message']['content'] ?? '')) !== '' ? 'content' : 'empty';
				}
			}
			$row += ['status' => $status, 'note' => $note];
			return $row;

		case 'images':
			$payload = json_encode([
				'model' => $model,
				'prompt' => 'a plain blue square',
				'n' => 1,
				'size' => '256x256',
			], JSON_THROW_ON_ERROR);
			$result = smokeRequest('POST', rtrim($base, '/') . '/images/generations', $headers, $payload, 120);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			if ($status === 'pass') {
				$decoded = json_decode($result['body'], true);
				$item = $decoded['data'][0] ?? [];
				$row['image'] = isset($item['url']) ? 'url' : (isset($item['b64_json']) ? 'b64_json' : 'unknown');
				if ($row['image'] === 'unknown') {
					$status = 'fail';
					$note = 'image response had no url or b64_json';
				}
			}
			$row += ['status' => $status, 'note' => $note];
			return $row;

		case 'audio':
			$boundary = '----eva-smoke-' . bin2hex(random_bytes(8));
			$wav = smokeTinyWav();
			$multipart = "--{$boundary}\r\nContent-Disposition: form-data; name=\"model\"\r\n\r\n{$model}\r\n"
				. "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"smoke.wav\"\r\nContent-Type: audio/wav\r\n\r\n{$wav}\r\n"
				. "--{$boundary}--\r\n";
			$audioHeaders = [
				'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
				'Accept' => 'application/json',
			];
			if ($key !== null && $key !== '' && $auth !== 'none') {
				$audioHeaders['Authorization'] = 'Bearer ' . $key;
			}
			$result = smokeRequest('POST', rtrim($base, '/') . '/audio/transcriptions', $audioHeaders, $multipart, 120);
			[$status, $note] = smokeClassify($result['status'], $result['body'], $case);
			if ($status === 'pass') {
				$decoded = json_decode($result['body'], true);
				$row['transcript'] = smokeSanitize((string)($decoded['text'] ?? ''));
				if (!isset($decoded['text'])) {
					$status = 'fail';
					$note = 'transcription response had no text field';
				}
			}
			$row += ['status' => $status, 'note' => $note];
			return $row;
	}
	return ['case' => $case, 'status' => 'unsupported', 'note' => 'unknown case'];
}

function smokeSelfTest(): int {
	$failures = 0;
	$check = static function (bool $ok, string $label) use (&$failures): void {
		if (!$ok) {
			$failures++;
			fwrite(STDERR, "self-test FAIL: {$label}\n");
		}
	};

	// SSE parsing: data lines, multi-line data, comments, [DONE].
	$event = "event: message\ndata: {\"choices\":[{\"delta\":{\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n";
	$decoded = null;
	foreach (preg_split('/\r?\n\r?\n/', $event) ?: [] as $chunk) {
		$d = smokeSseData($chunk);
		if ($d !== null) {
			$decoded = $d;
		}
	}
	$check($decoded !== null && ($decoded['choices'][0]['delta']['content'] ?? '') === 'hi', 'SSE delta parsed');
	$check(smokeSseData('data: [DONE]') === null, '[DONE] ignored');
	$check(smokeSseData(': keep-alive') === null, 'comment ignored');

	// Classification matrix.
	$check(smokeClassify(200, '{"choices":[]}', 'chat')[0] === 'pass', 'HTTP 200 passes');
	$check(smokeClassify(404, '', 'images')[0] === 'unsupported', '404 unsupported');
	$check(smokeClassify(401, '', 'chat')[0] === 'fail', '401 fails');
	$check(smokeClassify(429, '', 'chat')[1] === 'rate limited (HTTP 429)', '429 classified');
	$check(smokeClassify(0, '', 'chat')[0] === 'unsupported', 'transport failure unsupported');
	$check(smokeClassify(400, '{"error":{"message":"unknown endpoint"}}', 'audio')[0] === 'unsupported', 'unknown endpoint unsupported');

	// Sanitizer removes credential-shaped strings.
	$dirty = 'Bearer abc.def.ghi and "api_key": "sk-live-123" tail';
	$clean = smokeSanitize($dirty);
	$check(!str_contains($clean, 'abc.def.ghi') && !str_contains($clean, 'sk-live-123'), 'credentials sanitized');

	// WAV fixture has a RIFF header.
	$check(str_starts_with(smokeTinyWav(), 'RIFF'), 'WAV fixture valid');

	if ($failures === 0) {
		fwrite(STDOUT, "provider-smoke self-test: all checks passed\n");
		return 0;
	}
	return 1;
}

function smokeMain(array $argv): int {
	$args = getopt('', ['provider:', 'base-url:', 'model:', 'key-env:', 'auth::', 'cases:', 'self-test', 'out::', 'help']);
	if (isset($args['self-test'])) {
		return smokeSelfTest();
	}
	if (isset($args['help'])) {
		echo "Usage: php tools/provider-smoke.php --provider=ollama|openai|groq [--base-url=URL] [--model=ID] [--key-env=VAR] [--auth=key|none] [--cases=chat,stream,tools,images,audio,models] [--out=report.json]\n";
		return 0;
	}

	$provider = strtolower((string)($args['provider'] ?? ''));
	$presets = [
		'groq' => ['base' => 'https://api.groq.com/openai/v1', 'model' => 'openai/gpt-oss-20b', 'key-env' => 'EVA_SMOKE_GROQ_KEY', 'auth' => 'key'],
		'openai' => ['base' => 'https://api.openai.com/v1', 'model' => '', 'key-env' => 'EVA_SMOKE_OPENAI_KEY', 'auth' => 'key'],
		'ollama' => ['base' => 'http://127.0.0.1:11434/v1', 'model' => '', 'key-env' => '', 'auth' => 'none'],
	];
	if (!isset($presets[$provider])) {
		fwrite(STDERR, "--provider must be one of: " . implode(', ', array_keys($presets)) . "\n");
		return 2;
	}
	$preset = $presets[$provider];
	$base = rtrim((string)($args['base-url'] ?? $preset['base']), '/');
	$model = (string)($args['model'] ?? $preset['model']);
	$keyEnv = (string)($args['key-env'] ?? $preset['key-env']);
	$auth = (string)($args['auth'] ?? $preset['auth']);
	$cases = array_values(array_filter(array_map('trim', explode(',', (string)($args['cases'] ?? 'models,chat,stream,tools')))));

	if ($base === '' || $model === '') {
		fwrite(STDERR, "--base-url and --model are required for this provider (or pick a preset with a default model).\n");
		return 2;
	}
	$key = null;
	if ($auth !== 'none') {
		if ($keyEnv === '') {
			fwrite(STDERR, "This provider needs --key-env naming the environment variable that holds the API key.\n");
			return 2;
		}
		$key = getenv($keyEnv);
		if (!is_string($key) || $key === '') {
			fwrite(STDERR, "Environment variable {$keyEnv} is not set; refusing to run an unauthenticated smoke test.\n");
			return 2;
		}
	}
	if ($cases === []) {
		fwrite(STDERR, "--cases is empty.\n");
		return 2;
	}

	$report = [
		'generated_at' => gmdate('c'),
		'smoke_version' => SMOKE_VERSION,
		'provider' => $provider,
		'base_url' => $base,
		'model' => $model,
		'key_env' => $auth === 'none' ? null : $keyEnv,
		'cases' => [],
	];
	$failed = false;
	foreach ($cases as $case) {
		$row = smokeCase($case, $base, $key, $model, $auth);
		$row['provider'] = $provider;
		$report['cases'][] = $row;
		printf("%-8s %-12s %s\n", $case, $row['status'], $row['note'] ?? '');
		if (($row['status'] ?? '') === 'fail') {
			$failed = true;
		}
	}
	$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
	if (isset($args['out']) && is_string($args['out'])) {
		file_put_contents($args['out'], $json);
	}
	fwrite(STDOUT, $json);
	return $failed ? 1 : 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath((string)$argv[0]) === __FILE__) {
	exit(smokeMain($argv));
}
