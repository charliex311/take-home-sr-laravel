<?php

namespace Tests\Unit;

use App\Pixelforge\SignatureVerifier;
use PHPUnit\Framework\TestCase;

class SignatureVerifierTest extends TestCase
{
    private const SECRET = 'test-webhook-secret';

    private const BODY = '{"id":"evt_1","type":"generation.succeeded"}';

    private const NOW = 1_796_000_000;

    private function header(string $body = self::BODY, string $secret = self::SECRET, int $t = self::NOW): string
    {
        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret);
    }

    public function test_accepts_a_valid_signature()
    {
        $this->assertTrue((new SignatureVerifier)->verify($this->header(), self::BODY, self::SECRET, self::NOW));
    }

    public function test_rejects_a_signature_made_with_another_secret()
    {
        $this->assertFalse((new SignatureVerifier)->verify($this->header(secret: 'other-secret'), self::BODY, self::SECRET, self::NOW));
    }

    public function test_rejects_a_tampered_body()
    {
        $tampered = str_replace('succeeded', 'failed', self::BODY);

        $this->assertFalse((new SignatureVerifier)->verify($this->header(), $tampered, self::SECRET, self::NOW));
    }

    public function test_rejects_timestamps_more_than_300_seconds_away()
    {
        $verifier = new SignatureVerifier;

        $this->assertTrue($verifier->verify($this->header(t: self::NOW - 300), self::BODY, self::SECRET, self::NOW));
        $this->assertFalse($verifier->verify($this->header(t: self::NOW - 301), self::BODY, self::SECRET, self::NOW));
        $this->assertFalse($verifier->verify($this->header(t: self::NOW + 301), self::BODY, self::SECRET, self::NOW));
    }

    public function test_rejects_malformed_headers()
    {
        $verifier = new SignatureVerifier;
        $valid = hash_hmac('sha256', self::NOW.'.'.self::BODY, self::SECRET);

        foreach ([null, '', 'garbage', 'v1='.$valid, 't='.self::NOW, 't=abc,v1='.$valid, 't='.self::NOW.',v1='] as $header) {
            $this->assertFalse($verifier->verify($header, self::BODY, self::SECRET, self::NOW), "Header accepted: {$header}");
        }
    }

    public function test_accepts_any_matching_v1_signature()
    {
        $header = $this->header().',v1=deadbeef';

        $this->assertTrue((new SignatureVerifier)->verify($header, self::BODY, self::SECRET, self::NOW));
    }

    public function test_rejects_everything_without_a_secret()
    {
        $this->assertFalse((new SignatureVerifier)->verify($this->header(secret: ''), self::BODY, '', self::NOW));
    }
}
