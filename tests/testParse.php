<?php

namespace StarkCore\Utils;


// Replaces the outgoing HTTP layer (Request) before the core loads it, so this file runs in its own process
// (tests/test.php launches it): key parsing and signature checks run for real.
class Request
{
    public static $requests = [];
    public static $publicKeys = [];
    public static $items = null;
    public static $throw = null;
    public static $hasBody = false;
    public static $body = null;

    public static function fetch($host, $sdkVersion, $user, $method, $path, $payload = null, $query = null)
    {
        self::$requests[] = ["method" => $method, "path" => $path, "query" => $query];
        if (!is_null(self::$throw)) {
            throw self::$throw;
        }
        $contents = self::$items;
        if (is_null($contents)) {
            $contents = array_map(function ($privateKey) {
                return ["content" => $privateKey->publicKey()->toPem()];
            }, self::$publicKeys);
        }
        $json = self::$hasBody ? self::$body : ["publicKeys" => $contents];
        return new class($json) {
            private $json;

            function __construct($json)
            {
                $this->json = $json;
            }

            function json()
            {
                return $this->json;
            }
        };
    }
}


namespace Test\Parse;

require_once(__DIR__ . "/../vendor/autoload.php");

use Exception;
use EllipticCurve\Ecdsa;
use EllipticCurve\PrivateKey;
use EllipticCurve\Signature;
use StarkCore\Utils\Cache;
use StarkCore\Utils\Parse;
use StarkCore\Utils\Request;
use StarkCore\Utils\StarkHost;
use StarkCore\Error\InputErrors;
use StarkCore\Error\InternalServerError;
use StarkCore\Error\InvalidSignatureError;
use StarkCore\Error\UnknownError;


class TestParse
{
    const content = '{"event": {"id": "1"}}';
    const badPem = "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----";
    const rsaPem = "-----BEGIN PUBLIC KEY-----\nMIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDEcfaX34rSc1iLuleRjRXvU0K1\n4YX7KHdpzKAXKWlkSTe8R2kQLRHfU4o7lVEsAhs1m9yrCB7NHeujA/3A8P5yflVq\nA1TikGblHmUfnuY/aOyEfEjuoZAiDSqs6WRvHn6pVhzGHvzTajAVGaTU2p30Qnvj\nHcHxxLwWwHNeyqy3PQIDAQAB\n-----END PUBLIC KEY-----";
    const p256Pem = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEOKBIRO0luX95mpjwAY8rRe6HUiif\nQVnNeBNKvJY5WFj3yanmZk3RUI16ovceyJgg6fdTzH0LpOe5IIN+SWhOmA==\n-----END PUBLIC KEY-----";
    const wrongDerPem = "-----BEGIN PUBLIC KEY-----\nAgEB\n-----END PUBLIC KEY-----\n";
    const ed25519Pem = "-----BEGIN PUBLIC KEY-----\nMCowBQYDK2VwAyEAoYN1zug7KDxLu5fzhhpjRYQoiNN8PU9qGsapSXXnKGw=\n-----END PUBLIC KEY-----";

    const derKeyPem = "\n-----BEGIN PUBLIC KEY-----\nMFYwEAYHKoZIzj0CAQYFK4EEAAoDQgAEtC0tn1j4u57413grGOs7xzBuR2jExDV/\nMi/+C7SlvqVJzq40LuyimchdOqB2zn65KFBvsU6o07p+UD2unk7sPQ==\n-----END PUBLIC KEY-----\n";
    const derValid = "MEUCIQCByJr2/iveZUIdiv1Z5tMnVczIUmCvC7D0UVcRU3JiegIgb3gG/Sz4BJXnr6dEkJCEtL5zehqS9kdlKtHi3TSIlzQ=";
    const derHighS = "MEYCIQCByJr2/iveZUIdiv1Z5tMnVczIUmCvC7D0UVcRU3JiegIhAJCH+QLTB/tqGFBYu29ve0n8O2LMHFJY1pUAe6+braoN";
    const derExtraBytesAfterSequence = "MEUCIQCByJr2/iveZUIdiv1Z5tMnVczIUmCvC7D0UVcRU3JiegIgb3gG/Sz4BJXnr6dEkJCEtL5zehqS9kdlKtHi3TSIlzQFAA==";
    const derExtraElementInsideSequence = "MEgCIQCByJr2/iveZUIdiv1Z5tMnVczIUmCvC7D0UVcRU3JiegIgb3gG/Sz4BJXnr6dEkJCEtL5zehqS9kdlKtHi3TSIlzQCAQE=";
    const derThreeIntegers = "MAkCAQECAQECAQE=";
    const derTwoIntegersAndNull = "MAYCAQECAQEFAA==";
    const derPaddedInteger = "MEYCIQCByJr2/iveZUIdiv1Z5tMnVczIUmCvC7D0UVcRU3JiegIhAG94Bv0s+ASV56+nRJCQhLS+c3oakvZHZSrR4t00iJc0";
    const derLongFormLength = "MIFFAiEAgcia9v4r3mVCHYr9WebTJ1XMyFJgrwuw9FFXEVNyYnoCIG94Bv0s+ASV56+nRJCQhLS+c3oakvZHZSrR4t00iJc0";

    private $privateKeys;
    private $signature;

    private function setUp()
    {
        Cache::setStarkPublicKey(null);
        Request::$requests = [];
        Request::$items = null;
        Request::$throw = null;
        Request::$hasBody = false;
        Request::$body = null;
        $this->privateKeys = [new PrivateKey(), new PrivateKey(), new PrivateKey()];
        Request::$publicKeys = $this->privateKeys;
        $this->signature = Ecdsa::sign(self::content, $this->privateKeys[1])->toBase64();
    }

    private function verify($content = self::content)
    {
        return Parse::verify($content, $this->signature, "0.0.0", "v2", StarkHost::infra, null, "en-US", 15);
    }

    private function assertSame($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            throw new Exception($message . ": expected " . json_encode($expected) . ", got " . json_encode($actual));
        }
    }

    private function cachedPem()
    {
        $publicKey = Cache::getStarkPublicKey();
        return is_null($publicKey) ? null : $publicKey->toPem();
    }

    private function assertThrows($class, $label, $content = self::content)
    {
        try {
            $this->verify($content);
        } catch (\Throwable $error) {
            $this->assertSame($class, get_class($error), $label . " error class (" . $error->getMessage() . ")");
            return $error;
        }
        throw new Exception("nothing was raised for " . $label);
    }

    private function items($privateKeys, $foreignPems = [])
    {
        $items = array_map(function ($privateKey) {
            return ["content" => $privateKey->publicKey()->toPem()];
        }, $privateKeys);
        foreach ($foreignPems as $position => $pem) {
            array_splice($items, $position, 0, [["content" => $pem]]);
        }
        return $items;
    }

    private function nineKeys()
    {
        return array_map(function () {
            return new PrivateKey();
        }, range(1, 9));
    }

    public function testSignatureFromSecondKeyFetchesTenKeysOnce()
    {
        $this->setUp();
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame(1, count(Request::$requests), "request count");
        $this->assertSame("/public-key", Request::$requests[0]["path"], "path");
        $this->assertSame(["limit" => 10], Request::$requests[0]["query"], "query");
    }

    public function testStaleCacheIsNotUsedAndTheFirstKeyIsCached()
    {
        $this->setUp();
        Cache::setStarkPublicKey((new PrivateKey())->publicKey());
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame(1, count(Request::$requests), "request count");
        $this->assertSame($this->privateKeys[0]->publicKey()->toPem(), $this->cachedPem(), "cached key");
    }

    public function testOlderKeyRemovedFromTheApiIsRejected()
    {
        $this->setUp();
        $this->verify();
        Request::$publicKeys = [$this->privateKeys[0]];
        $this->assertThrows(InvalidSignatureError::class, "removed key");
    }

    public function testNoMatchFetchesOnceAndRaises()
    {
        $this->setUp();
        Request::$publicKeys = [new PrivateKey(), new PrivateKey()];
        $error = $this->assertThrows(InvalidSignatureError::class, "no match");
        $this->assertSame("The provided signature and content do not match the Stark public key", $error->getMessage(), "message");
        $this->assertSame(1, count(Request::$requests), "request count");
    }

    public function testTamperedContentIsRejected()
    {
        $this->setUp();
        $this->signature = Ecdsa::sign(self::content, $this->privateKeys[0])->toBase64();
        $this->assertThrows(InvalidSignatureError::class, "tampered content", self::content . " ");
    }

    public function testEmptyListDropsTheCachedKey()
    {
        $this->setUp();
        Cache::setStarkPublicKey($this->privateKeys[0]->publicKey());
        Request::$publicKeys = [];
        $this->assertThrows(InvalidSignatureError::class, "empty list");
        $this->assertSame(null, $this->cachedPem(), "cached key");
    }

    public function testListWithoutUsableKeyDropsTheCachedKey()
    {
        $this->setUp();
        Cache::setStarkPublicKey($this->privateKeys[0]->publicKey());
        Request::$items = [["content" => self::rsaPem], ["content" => self::badPem]];
        $this->assertThrows(InvalidSignatureError::class, "no usable key");
        $this->assertSame(null, $this->cachedPem(), "cached key");
    }

    public function testUnusableKeyAtFirstAndMiddlePositionIsSkipped()
    {
        $cases = [
            "bad" => [0, self::badPem],
            "rsa" => [4, self::rsaPem],
            "ed25519" => [0, self::ed25519Pem],
            "p256" => [0, self::p256Pem],
            "wrongDer" => [0, self::wrongDerPem],
        ];
        foreach ($cases as $label => [$position, $pem]) {
            $keys = $this->nineKeys();
            $this->setUp();
            Request::$items = $this->items($keys, [$position => $pem]);
            $this->signature = Ecdsa::sign(self::content, $keys[8])->toBase64();
            $this->assertSame(self::content, $this->verify(), "verified content for " . $label . " at position " . $position);
        }
    }

    public function testUnusableKeyAtLastPositionIsSkippedBeforeRejectingAnUnlistedSigner()
    {
        $unusable = [
            "ed25519" => self::ed25519Pem,
            "p256" => self::p256Pem,
            "rsa" => self::rsaPem,
            "bad" => self::badPem,
            "wrong structure DER" => self::wrongDerPem,
        ];
        foreach ($unusable as $label => $pem) {
            $keys = $this->nineKeys();
            $this->setUp();
            Request::$items = $this->items($keys, [9 => $pem]);
            $this->signature = Ecdsa::sign(self::content, new PrivateKey())->toBase64();
            $this->assertThrows(InvalidSignatureError::class, "unlisted signer with a last " . $label . " key");
            $this->assertSame($keys[0]->publicKey()->toPem(), $this->cachedPem(), "cached key for " . $label);
        }
    }

    public function testSignatureFromTheTenthKeyIsAcceptedWithOneFetch()
    {
        $this->setUp();
        $keys = array_merge($this->nineKeys(), [new PrivateKey()]);
        Request::$publicKeys = $keys;
        $this->signature = Ecdsa::sign(self::content, $keys[9])->toBase64();
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame(1, count(Request::$requests), "request count");
    }

    public function testItemWithoutStringContentIsSkipped()
    {
        $this->setUp();
        Request::$items = [["x" => 1], ["content" => 5], "text", null, ["content" => $this->privateKeys[1]->publicKey()->toPem()]];
        $this->assertSame(self::content, $this->verify(), "verified content");
    }

    public function testOnlyTheFirstUsableKeyIsCached()
    {
        $keys = $this->nineKeys();
        $this->setUp();
        Request::$items = $this->items($keys, [0 => self::p256Pem, 1 => self::badPem]);
        $this->signature = Ecdsa::sign(self::content, $keys[2])->toBase64();
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame($keys[0]->publicKey()->toPem(), $this->cachedPem(), "cached key");
    }

    public function testUnreadableKeysAndWrongStructureSignaturesDoNotEscapeUnderAThrowingErrorHandler()
    {
        set_error_handler(function ($severity, $message, $file, $line) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $this->testUnusableKeyAtFirstAndMiddlePositionIsSkipped();
            $this->testUnusableKeyAtLastPositionIsSkippedBeforeRejectingAnUnlistedSigner();
            $this->testMalformedSignaturesMakeNoRequest();
            $this->testResponseWithoutAListOfPublicKeysRaisesUnknownError();
        } finally {
            restore_error_handler();
        }
    }

    public function testResponseWithoutAListOfPublicKeysRaisesUnknownError()
    {
        foreach ([[], null, 5, ["publicKeys" => "abc"], ["publicKeys" => null]] as $body) {
            $this->setUp();
            Cache::setStarkPublicKey($this->privateKeys[0]->publicKey());
            Request::$hasBody = true;
            Request::$body = $body;
            $error = $this->assertThrows(UnknownError::class, "body " . json_encode($body));
            $this->assertSame(true, strpos($error->getMessage(), "publicKeys") !== false, "message names publicKeys");
            $this->assertSame($this->privateKeys[0]->publicKey()->toPem(), $this->cachedPem(), "cached key");
        }
    }

    public function testTransportErrorsReachTheCallerUnchangedAndKeepTheCachedKey()
    {
        $errors = [new InternalServerError(), new UnknownError("http 503"), new InputErrors([["code" => "x", "message" => "y"]])];
        foreach ($errors as $expected) {
            $this->setUp();
            Cache::setStarkPublicKey($this->privateKeys[0]->publicKey());
            Request::$throw = $expected;
            $error = $this->assertThrows(get_class($expected), get_class($expected));
            $this->assertSame($expected, $error, "raised error");
            $this->assertSame($this->privateKeys[0]->publicKey()->toPem(), $this->cachedPem(), "cached key");
        }
    }

    public function testMalformedSignaturesMakeNoRequest()
    {
        $utcTime = "\x17\x0D" . "700101000000Z";
        $validDer = Ecdsa::sign(self::content, new PrivateKey())->toDer();
        $malformed = [
            "garbage" => "something is definitely wrong",
            "empty" => "",
            "null" => null,
            "not base64" => "%%%not base64%%%",
            "trailing bytes" => base64_encode($validDer . "\x00\x01"),
            "loose INTEGER" => "AgEB",
            "two OCTET STRINGs" => "MAYEAUEEAUI=",
            "two empty SEQUENCEs" => "MAQwADAA",
            "INTEGER and OID" => "MAYCAQEGASo=",
            "length near PHP_INT_MAX" => base64_encode(hex2bin("30883FFFFFFFFFFFFFFF")),
            "two UTCTimes" => base64_encode("\x30\x1E" . $utcTime . $utcTime),
        ];
        foreach ($malformed as $label => $signature) {
            $this->setUp();
            $this->signature = $signature;
            $error = $this->assertThrows(InvalidSignatureError::class, $label);
            $this->assertSame("The provided signature is not valid", $error->getMessage(), $label . " message");
            $this->assertSame(0, count(Request::$requests), $label . " request count");
        }
    }

    private function assertRejectedBeforeAnyRequest($signature)
    {
        $this->setUp();
        Request::$items = [["content" => self::derKeyPem]];
        $this->signature = $signature;
        try {
            $this->verify();
        } catch (InvalidSignatureError $error) {
            $this->assertSame(0, count(Request::$requests), "request count");
            $this->assertSame("The provided signature is not valid", $error->getMessage(), "message");
            return;
        }
        throw new Exception("the signature was accepted");
    }

    public function testBytesAfterTheSignatureSequenceAreRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derExtraBytesAfterSequence);
    }

    public function testExtraElementInsideTheSignatureSequenceIsRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derExtraElementInsideSequence);
    }

    public function testSequenceOfThreeIntegersIsRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derThreeIntegers);
    }

    public function testSequenceOfTwoIntegersAndNullIsRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derTwoIntegersAndNull);
    }

    // Both vectors are valid ECDSA signatures of derKeyPem that the previous release accepted with one request.
    public function testNonMinimalIntegerIsRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derPaddedInteger);
    }

    public function testLongFormSequenceLengthIsRejectedBeforeAnyRequest()
    {
        $this->assertRejectedBeforeAnyRequest(self::derLongFormLength);
    }

    // Guard: born green; the canonical comparison must keep the real signatures (low-s and high-s) of the sandbox.
    public function testCanonicalSignaturesOfTheSandboxAreAcceptedWithOneRequest()
    {
        foreach (["low s" => self::derValid, "high s" => self::derHighS] as $label => $signature) {
            $this->setUp();
            Request::$items = [["content" => self::derKeyPem]];
            $this->signature = $signature;
            $this->assertSame(self::content, $this->verify(), "verified content for " . $label);
            $this->assertSame(1, count(Request::$requests), $label . " request count");
        }
    }

    // Guard: born green; r and s with the high bit set or that lose their leading zero byte must survive the comparison.
    public function testSignaturesProducedByTheLibraryStillVerify()
    {
        for ($index = 0; $index < 50; $index++) {
            $this->setUp();
            $privateKey = new PrivateKey();
            Request::$publicKeys = [$privateKey];
            $content = "message " . $index . " " . bin2hex(random_bytes(8));
            $this->signature = Ecdsa::sign($content, $privateKey)->toBase64();
            $this->assertSame($content, $this->verify($content), "verified content for message " . $index);
            $this->assertSame(1, count(Request::$requests), "request count for message " . $index);
        }
    }

    // Guard: born green; a short or high-bit canonical encoding is not a structural defect: it costs one request.
    public function testCanonicalShortAndHighBitIntegersAreNotRejectedStructurally()
    {
        $pairs = [
            "r=1, s=1" => [gmp_init(1), gmp_init(1)],
            "short r, high-bit s" => [gmp_pow(2, 200), gmp_add(gmp_pow(2, 255), 5)],
            "high-bit r, one byte s" => [gmp_pow(2, 255), gmp_init(200)],
        ];
        foreach ($pairs as $label => [$r, $s]) {
            $this->setUp();
            $this->signature = (new Signature($r, $s))->toBase64();
            $error = $this->assertThrows(InvalidSignatureError::class, $label);
            $this->assertSame("The provided signature and content do not match the Stark public key", $error->getMessage(), $label . " message");
            $this->assertSame(1, count(Request::$requests), $label . " request count");
        }
    }

    public function testPublicSurfaceOfParseAndCacheIsUnchanged()
    {
        $this->assertSame(["parseAndVerify", "verify"], $this->publicMethods(Parse::class), "Parse methods");
        $this->assertSame(["getStarkPublicKey", "setStarkPublicKey"], $this->publicMethods(Cache::class), "Cache methods");
    }

    private function publicMethods($class)
    {
        $names = array_map(function ($method) {
            return $method->getName();
        }, (new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($names);
        return $names;
    }
}

$test = new TestParse();
$failures = 0;
foreach (get_class_methods($test) as $name) {
    if (strpos($name, "test") !== 0) {
        continue;
    }
    try {
        $test->$name();
        echo "PASS " . $name . "\n";
    } catch (\Throwable $error) {
        $failures++;
        echo "FAIL " . $name . ": " . get_class($error) . ": " . $error->getMessage() . "\n";
    }
}
if ($failures > 0) {
    echo "\n" . $failures . " test(s) failed\n";
    exit(1);
}
echo "\n\nParse:\n\t- verify against every public key - OK\n";
