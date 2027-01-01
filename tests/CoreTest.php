<?php

declare(strict_types=1);

namespace PqcAgility\Tests;

use PHPUnit\Framework\TestCase;
use PqcAgility\Core;
use PqcAgility\PqcaException;

/** The sans-I/O core: keys resolved by the application, no database. */
final class CoreTest extends TestCase
{
    use Support;

    private Core $core;

    protected function setUp(): void
    {
        $this->core = new Core(['config_version' => 1, 'profile' => 'development', 'io' => 'native']);
    }

    private function fieldKeys(string $label): string
    {
        $b = ['org_id' => self::uuid7(), 'key_label' => $label, 'key_version' => 1];
        return $this->core->importFieldKeys(
            ['binding' => $b, 'status' => 'active', 'cipher' => 'AES-256-CTR', 'mode' => 'symmetric',
             'key_b64' => base64_encode(random_bytes(32))],
            ['binding' => $b, 'status' => 'active', 'algorithm' => 'HMAC-SHA512',
             'secret_b64' => base64_encode(random_bytes(64))],
            [['binding' => $b, 'status' => 'active', 'algorithm' => 'HMAC-SHA256',
              'key_b64' => base64_encode(random_bytes(32))]],
        );
    }

    public function testFieldsBlindIndexesLogFieldsAndRelease(): void
    {
        $e = $this->assertReason('invalid_config', fn () => new Core(
            ['config_version' => 1, 'profile' => 'development', 'io' => 'rust'],
        ));
        self::assertStringContainsString('engine form', $e->detail);

        $keys = $this->fieldKeys('php-core');
        $row = [self::uuid7()];
        // Any bytes survive, including NUL and bytes that are not UTF-8.
        $plain = "MRN-0001\0\xff\xfe";
        $v = $this->core->protectField($keys, 'patients', 'mrn', $row, $plain, 'mrn-0001');
        self::assertSame($plain, $this->core->openField($keys, 'patients', 'mrn', $row, $v));
        self::assertSame(
            [base64_decode($v['blind_index_b64'])],
            $this->core->blindIndexes($keys, 'patients', 'mrn', 'mrn-0001'),
        );
        // A value moved to another record or column is refused.
        $this->assertReason('mac_invalid', fn () => $this->core->openField($keys, 'patients', 'mrn', [self::uuid7()], $v));
        $this->assertReason('mac_invalid', fn () => $this->core->openField($keys, 'patients', 'note', $row, $v));

        $id = self::uuid7();
        $log = $this->core->protectLogField($keys, 'api', 'email', $id, 'a@b.example');
        self::assertSame('a@b.example', $this->core->openLogField($keys, 'api', 'email', $id, $log));

        self::assertTrue($this->core->releaseKeys($keys));
        self::assertFalse($this->core->releaseKeys($keys));
        $this->assertReason('key_not_found', fn () => $this->core->openField($keys, 'patients', 'mrn', $row, $v));
    }

    public function testKemSignatureMacDigest(): void
    {
        $k = $this->core->generateKey('X25519MLKEM768');
        $e = $this->core->kemEncapsulate('X25519MLKEM768', $k['public']);
        self::assertSame($e['shared_secret'], $this->core->kemDecapsulate('X25519MLKEM768', $k['secret'], $e['ciphertext']));
        self::assertSame(64, strlen($e['shared_secret']));

        foreach (['ML-DSA-65', 'MLDSA65-Ed25519-SHA512'] as $algorithm) {
            $k = $this->core->generateKey($algorithm);
            $sig = $this->core->sign($algorithm, $k['secret'], 'message');
            self::assertTrue($this->core->verify($algorithm, $k['public'], 'message', $sig));
            self::assertFalse($this->core->verify($algorithm, $k['public'], 'other', $sig));
        }
        // Checked against PHP's own implementations.
        $key = random_bytes(64);
        self::assertSame(hash_hmac('sha512', 'd', $key, true), $this->core->mac('HMAC-SHA512', $key, 'd'));
        self::assertSame(hash('sha256', 'abc', true), $this->core->digest('SHA-256', 'abc'));
        self::assertNull($this->core->generateKey('AES-256-CTR')['public']);
        $this->assertReason('algorithm_not_served', fn () => $this->core->generateKey('Ed25519'));
    }

    public function testWireEnvelopes(): void
    {
        [$sender, $receiver] = [self::uuid7(), self::uuid7()];
        $ds = $this->core->generateKey('ML-DSA-65');
        $kem = $this->core->generateKey('ML-KEM-768');
        $signer = ['binding' => ['org_id' => $sender, 'key_label' => 'pay-sign', 'key_version' => 1],
            'status' => 'active', 'algorithm' => 'ML-DSA-65', 'public_key_b64' => base64_encode($ds['public'])];
        $recipient = ['binding' => ['org_id' => $receiver, 'key_label' => 'pay-in', 'key_version' => 1],
            'status' => 'active', 'cipher' => 'AES-256-CTR', 'mode' => 'kem', 'algorithm' => 'ML-KEM-768',
            'public_key_b64' => base64_encode($kem['public'])];
        $out = $this->core->importWireKeys($signer + ['secret_b64' => base64_encode($ds['secret'])], $recipient);
        $in = $this->core->importWireKeys($signer, $recipient + ['private_key_b64' => base64_encode($kem['secret'])]);
        $now = (int) (microtime(true) * 1_000_000); // microseconds
        $payload = '{"amount":"10.00"}';
        $envelope = $this->core->sealWire($out, [
            'channel' => 'b2b', 'sender_org_id' => $sender, 'receiver_org_id' => $receiver,
            'signer_key_label' => 'pay-sign', 'signer_key_version' => 1,
            'recipient_key_label' => 'pay-in', 'recipient_key_version' => 1,
            'message_id' => self::uuid7(), 'endpoint' => 'POST /v1/payments', 'sent_datetime_epoch' => $now,
        ], $payload);
        self::assertSame('pay-sign', $this->core->parseWire($envelope)['signer_key_label']);
        $opened = $this->core->openWire($in, $envelope, $receiver, 'b2b', $now, 300, endpoint: 'POST /v1/payments');
        self::assertSame($payload, $opened['payload']);
        $this->assertReason('replay_detected', fn () => $this->core->openWire(
            $in,
            $envelope,
            $receiver,
            'b2b',
            $now,
            300,
            messageIdSeen: true,
        ));
    }

    public function testSubjectFields(): void
    {
        $keys = $this->fieldKeys('records');
        $subjectKey = $this->core->generateKey('AES-256-CTR')['secret'];
        [$row, $subject, $keyId] = [[self::uuid7()], self::uuid7(), self::uuid7()];
        $v = $this->core->protectSubjectField($keys, 'records', 'diagnosis', $row, $subject, $keyId, $subjectKey, 'flu');
        $id = $this->core->verifySubjectField($keys, 'records', 'diagnosis', $row, $subject, $keyId, $v);
        self::assertSame('flu', $this->core->decryptSubjectField($id, $subjectKey));
        $this->assertReason('not_verified', fn () => $this->core->decryptSubjectField($id, $subjectKey));
        // Another subject key (for example a swapped wrapped-key row): refused by the key
        // commitment before anything is decrypted.
        $otherKey = $this->core->generateKey('AES-256-CTR')['secret'];
        $id = $this->core->verifySubjectField($keys, 'records', 'diagnosis', $row, $subject, $keyId, $v);
        $this->assertReason('subject_key_mismatch', fn () => $this->core->decryptSubjectField($id, $otherKey));
    }

    public function testOpenFileWithFileIdRefusesAnotherValidFile(): void
    {
        $keys = $this->fieldKeys('docs');
        $stream = static function (string $bytes) {
            $s = fopen('php://temp', 'w+b');
            fwrite($s, $bytes);
            rewind($s);
            return $s;
        };
        $ids = [self::uuid7(), self::uuid7()];
        $objects = [];
        foreach ($ids as $i => $id) {
            $objects[$i] = $stream('');
            $this->core->sealFile($keys, $id, $stream(random_bytes(5000 + $i)), $objects[$i], 4096);
        }
        self::assertSame(5000, $this->core->openFile($keys, $objects[0], $stream(''), $ids[0]));
        $out = $stream('');
        try {
            $this->core->openFile($keys, $objects[1], $out, $ids[0]);
            self::fail('another file was opened');
        } catch (PqcaException $e) {
            self::assertSame('context_mismatch', $e->reason);
        }
        self::assertSame('', stream_get_contents($out, -1, 0));
    }

    public function testFileStreams(): void
    {
        $keys = $this->fieldKeys('docs');
        $stream = static function (string $bytes) {
            $s = fopen('php://temp', 'w+b');
            fwrite($s, $bytes);
            rewind($s);
            return $s;
        };
        foreach ([0, 15, 4096, 4096 * 3 + 7] as $size) {
            $data = $size === 0 ? '' : random_bytes($size);
            $sealed = $stream('');
            $info = $this->core->sealFile($keys, self::uuid7(), $stream($data), $sealed, 4096);
            self::assertSame($size, (int) $info['plaintext_length']);
            $out = $stream('');
            self::assertSame($size, $this->core->openFile($keys, $sealed, $out));
            self::assertSame($data, stream_get_contents($out, -1, 0));
        }
        $bytes = stream_get_contents($sealed, -1, 0);
        $changed = $bytes;
        $changed[200] = $changed[200] ^ "\x01";
        foreach ([$changed, substr($bytes, 0, -40), substr($bytes, 0, 10), ''] as $bad) {
            try {
                $this->core->openFile($keys, $stream($bad), $stream(''));
            } catch (PqcaException) {
                $this->addToAssertionCount(1);
                continue;
            }
            self::fail('a damaged file was opened');
        }
    }

    public function testRangesAndVerificationModes(): void
    {
        $keys = $this->fieldKeys('docs');
        $stream = static function (string $bytes) {
            $s = fopen('php://temp', 'w+b');
            fwrite($s, $bytes);
            rewind($s);
            return $s;
        };
        $data = random_bytes(4096 * 3 + 7);
        $id = self::uuid7();
        $sealed = $stream('');
        $info = $this->core->sealFile($keys, $id, $stream($data), $sealed, 4096);
        $bytes = stream_get_contents($sealed, -1, 0);
        self::assertSame(strlen($bytes), (int) $info['object_length']);
        foreach ([[0, 1], [4090, 20], [4096, 4096], [0, strlen($data)], [strlen($data) - 3, 3]] as [$offset, $length]) {
            $out = $stream('');
            self::assertSame($length, $this->core->openFileRange($keys, $stream($bytes), $offset, $length, $out, $id));
            self::assertSame(substr($data, $offset, $length), stream_get_contents($out, -1, 0));
        }
        $this->assertReason('invalid_input', fn () => $this->core->openFileRange($keys, $stream($bytes), strlen($data), 1, $stream('')));
        $this->assertReason('invalid_input', fn () => $this->core->openFileRange($keys, $stream($bytes), 5, 0, $stream('')));
        foreach (['whole_file', 'progressive'] as $mode) {
            $out = $stream('');
            self::assertSame(strlen($data), $this->core->openFile($keys, $stream($bytes), $out, $id, $mode));
            self::assertSame($data, stream_get_contents($out, -1, 0));
        }
        // A changed third chunk: whole_file writes nothing; progressive has written the first two.
        $changed = $bytes;
        $i = strlen($changed) - 2000;
        $changed[$i] = $changed[$i] ^ "\x01";
        foreach (['whole_file' => 0, 'progressive' => 8192] as $mode => $written) {
            $out = $stream('');
            try {
                $this->core->openFile($keys, $stream($changed), $out, $id, $mode);
                self::fail("a changed file was opened ($mode)");
            } catch (PqcaException) {
                self::assertSame($written, strlen(stream_get_contents($out, -1, 0)), $mode);
            }
        }
        $this->assertReason('invalid_request', fn () => $this->core->openFile($keys, $stream($bytes), $stream(''), $id, 'eventually'));
    }

    /** A worker makes millions of calls in one process: they must not accumulate memory. */
    public function testCallsDoNotAccumulateMemory(): void
    {
        $config = ['config_version' => 1, 'profile' => 'development'];
        $core = new Core($config);
        $calls = static function (int $times) use ($core, $config): void {
            for ($i = 0; $i < $times; $i++) {
                $core->digest('SHA-256', 'abc');
                try {
                    $core->digest('unknown', 'abc');
                } catch (PqcaException) {
                    // An error is read from the library in the same way as a response.
                }
                (new Core($config))->close();
            }
        };
        $calls(100);
        $before = memory_get_usage();
        $calls(2000);
        self::assertLessThan(2000 * 8, memory_get_usage() - $before);
    }
}
