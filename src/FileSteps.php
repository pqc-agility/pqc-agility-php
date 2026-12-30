<?php

declare(strict_types=1);

namespace PqcAgility;

/**
 * The whole-file steps shared by the engine and core handles (Blueprint Section 9.4): constant
 * memory; the application's streams carry the bytes, and the library seals, checks, and opens
 * each chunk. The handles differ only in how a file's keys are named: a key label (engine) or an
 * imported key set (core).
 *
 * @internal
 */
trait FileSteps
{
    /**
     * @param array<string, mixed> $start the start request without chunk_size
     * @param resource $source
     * @param resource $target
     * @return array<string, mixed>
     */
    private function sealStream(array $start, $source, $target, int $chunkSize): array
    {
        $begin = $this->call('seal_file_start', $start + ['chunk_size' => $chunkSize]);
        $state = $begin['file_state_id'];
        $written = 0;
        try {
            $written += self::write($target, self::unb64($begin['prefix_b64']));
            $chunk = self::read($source, $chunkSize);
            do {
                $next = strlen($chunk) === $chunkSize ? self::read($source, $chunkSize) : '';
                $final = $next === '';
                $r = $this->call('seal_file_chunk', [
                    'file_state_id' => $state, 'plaintext_b64' => self::b64($chunk), 'is_final' => $final,
                ]);
                $written += self::write($target, self::unb64($r['ciphertext_b64']));
                $chunk = $next;
            } while (!$final);
            $r = $this->call('seal_file_finish', ['file_state_id' => $state]);
        } catch (\Throwable $e) {
            $this->call('file_close', ['file_state_id' => $state]);
            throw $e;
        }
        $written += self::write($target, self::unb64($r['suffix_b64']));
        unset($r['suffix_b64']);
        $r['object_length'] = (string) $written;
        return $r;
    }

    /**
     * Opens the whole object: in "whole_file" mode every chunk is checked before any plaintext is
     * written (two passes over `$source`); in "progressive" mode each chunk is written once it is
     * checked.
     *
     * @param array<string, string> $keys key_label or keys_id
     * @param resource $source
     * @param resource $target
     */
    private function openStream(array $keys, $source, $target, string $mode, ?string $fileId): int
    {
        if ($mode !== 'whole_file' && $mode !== 'progressive') {
            throw new PqcaException('invalid_request', 'mode is whole_file or progressive');
        }
        [$info, $prefix, $footer] = $this->openStart($keys, $source, $fileId);
        $state = $info['file_state_id'];
        $count = (int) $info['chunk_count'];
        try {
            if ($mode === 'whole_file') {
                $request = $keys + ['prefix_b64' => self::b64($prefix)];
                if ($fileId !== null) {
                    $request['file_id'] = $fileId;
                }
                $checking = $this->call('verify_file_start', $request)['file_state_id'];
                try {
                    for ($index = 0; $index < $count; $index++) {
                        $this->call('verify_file_chunk', [
                            'file_state_id' => $checking,
                            'ciphertext_b64' => self::b64($this->chunkAt($state, $source, $index)),
                            'is_final' => $index === $count - 1,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $this->call('file_close', ['file_state_id' => $checking]);
                    throw $e;
                }
                $this->call('verify_file_finish', ['file_state_id' => $checking, 'footer_b64' => self::b64($footer)]);
            }
            for ($index = 0; $index < $count; $index++) {
                $r = $this->call('open_file_chunk', [
                    'file_state_id' => $state, 'index' => $index,
                    'ciphertext_b64' => self::b64($this->chunkAt($state, $source, $index)),
                ]);
                self::write($target, self::unb64($r['plaintext_b64']));
            }
        } finally {
            $this->call('file_close', ['file_state_id' => $state]);
        }
        return (int) $info['plaintext_length'];
    }

    /**
     * Writes `$length` plaintext bytes from `$offset`, reading only the chunks that hold them.
     *
     * @param array<string, string> $keys key_label or keys_id
     * @param resource $source
     * @param resource $target
     */
    private function openRange(array $keys, $source, int $offset, int $length, $target, ?string $fileId): int
    {
        [$info] = $this->openStart($keys, $source, $fileId);
        $state = $info['file_state_id'];
        $written = 0;
        try {
            $r = $this->call('file_chunks_for_range', [
                'file_state_id' => $state, 'offset' => $offset, 'length' => $length,
            ]);
            $size = (int) $info['chunk_size'];
            for ($index = (int) $r['first'], $last = (int) $r['last']; $index <= $last; $index++) {
                $plain = self::unb64($this->call('open_file_chunk', [
                    'file_state_id' => $state, 'index' => $index,
                    'ciphertext_b64' => self::b64($this->chunkAt($state, $source, $index)),
                ])['plaintext_b64']);
                $begin = max($offset - $index * $size, 0);
                $end = min($offset + $length - $index * $size, strlen($plain));
                $written += self::write($target, substr($plain, $begin, $end - $begin));
            }
        } finally {
            $this->call('file_close', ['file_state_id' => $state]);
        }
        return $written;
    }

    /**
     * Reads the prefix and footer, then starts opening (the file signature is verified here).
     *
     * @param array<string, string> $keys
     * @param resource $source
     * @return array{0: array<string, mixed>, 1: string, 2: string}
     */
    private function openStart(array $keys, $source, ?string $fileId): array
    {
        self::seek($source, 0, SEEK_END);
        $end = ftell($source);
        if ($end === false || $end < 16) {
            throw new PqcaException('invalid_request', 'the sealed object is too short');
        }
        self::seek($source, 0);
        $prefixLength = (int) $this->call('file_prefix_length', [
            'head_b64' => self::b64(self::readExactly($source, 8)),
        ])['length'];
        self::seek($source, $end - 8);
        $footerLength = (int) $this->call('file_footer_length', [
            'tail_b64' => self::b64(self::readExactly($source, 8)),
        ])['length'];
        // Lengths read from the object must fit inside it before they are used to seek.
        if ($prefixLength + $footerLength + 8 > $end) {
            throw new PqcaException('invalid_request', 'the sealed object is truncated');
        }
        self::seek($source, 0);
        $prefix = self::readExactly($source, $prefixLength);
        self::seek($source, $end - 8 - $footerLength);
        $footer = self::readExactly($source, $footerLength);
        $request = $keys + ['prefix_b64' => self::b64($prefix), 'footer_b64' => self::b64($footer)];
        if ($fileId !== null) {
            $request['file_id'] = $fileId;
        }
        return [$this->call('open_file_start', $request), $prefix, $footer];
    }

    /** @param resource $source */
    private function chunkAt(string $state, $source, int $index): string
    {
        $at = $this->call('file_chunk_location', ['file_state_id' => $state, 'index' => $index]);
        self::seek($source, (int) $at['offset']);
        return self::readExactly($source, (int) $at['length']);
    }

    /**
     * Up to `$length` bytes, fewer only at the end of the stream.
     *
     * @param resource $stream
     */
    private static function read($stream, int $length): string
    {
        $bytes = '';
        while (($left = $length - strlen($bytes)) > 0 && !feof($stream)) {
            $part = fread($stream, $left);
            if ($part === false) {
                throw new PqcaException('io_error', 'the source stream cannot be read');
            }
            $bytes .= $part;
        }
        return $bytes;
    }

    /** @param resource $stream */
    private static function readExactly($stream, int $length): string
    {
        $bytes = self::read($stream, $length);
        if (strlen($bytes) !== $length) {
            throw new PqcaException('invalid_request', 'the sealed object is truncated');
        }
        return $bytes;
    }

    /**
     * Writes all of `$bytes`; returns their length.
     *
     * @param resource $stream
     */
    private static function write($stream, #[\SensitiveParameter] string $bytes): int
    {
        for ($done = 0, $length = strlen($bytes); $done < $length; $done += $n) {
            $n = fwrite($stream, $done === 0 ? $bytes : substr($bytes, $done));
            if ($n === false || $n === 0) {
                throw new PqcaException('io_error', 'the target stream cannot be written');
            }
        }
        return strlen($bytes);
    }

    /** @param resource $stream */
    private static function seek($stream, int $offset, int $whence = SEEK_SET): void
    {
        if (fseek($stream, $offset, $whence) !== 0) {
            throw new PqcaException('io_error', 'the source stream is not seekable');
        }
    }
}
