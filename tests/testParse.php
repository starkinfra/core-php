<?php

namespace StarkCore\Utils;


// Replaces the outgoing HTTP layer (Request) before the core loads it, so this file runs in its own process
// (tests/test.php launches it): key parsing and signature checks run for real.
class Request
{
    public static $requests = [];
    public static $publicKeys = [];

    public static function fetch($host, $sdkVersion, $user, $method, $path, $payload = null, $query = null)
    {
        self::$requests[] = ["method" => $method, "path" => $path, "query" => $query];
        $contents = array_map(function ($privateKey) {
            return ["content" => $privateKey->publicKey()->toPem()];
        }, self::$publicKeys);
        return new class($contents) {
            private $contents;

            function __construct($contents)
            {
                $this->contents = $contents;
            }

            function json()
            {
                return ["publicKeys" => $this->contents];
            }
        };
    }
}


namespace Test\Parse;

require_once(__DIR__ . "/../vendor/autoload.php");

use Exception;
use EllipticCurve\Ecdsa;
use EllipticCurve\PrivateKey;
use StarkCore\Utils\Cache;
use StarkCore\Utils\Parse;
use StarkCore\Utils\Request;
use StarkCore\Utils\StarkHost;
use StarkCore\Error\InvalidSignatureError;


class TestParse
{
    const content = '{"event": {"id": "1"}}';

    private $privateKeys;
    private $signature;

    private function setUp()
    {
        Cache::setStarkPublicKey(null);
        Request::$requests = [];
        $this->privateKeys = [new PrivateKey(), new PrivateKey(), new PrivateKey()];
        Request::$publicKeys = $this->privateKeys;
        $this->signature = Ecdsa::sign(self::content, $this->privateKeys[1])->toBase64();
    }

    private function verify()
    {
        return Parse::verify(self::content, $this->signature, "0.0.0", "v2", StarkHost::infra, null, "en-US", 15);
    }

    private function assertSame($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            throw new Exception($message . ": expected " . json_encode($expected) . ", got " . json_encode($actual));
        }
    }

    private function assertInvalidSignature()
    {
        try {
            $this->verify();
        } catch (InvalidSignatureError $error) {
            $this->assertSame("The provided signature and content do not match the Stark public key", $error->getMessage(), "error message");
            return;
        }
        throw new Exception("InvalidSignatureError was not raised");
    }

    private function pems($privateKeys)
    {
        return array_map(function ($privateKey) {
            return $privateKey->publicKey()->toPem();
        }, $privateKeys);
    }

    public function testSignatureFromSecondKeyIsAccepted()
    {
        $this->setUp();
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame(1, count(Request::$requests), "request count");
    }

    public function testRequestAsksForTenKeys()
    {
        $this->setUp();
        $this->verify();
        $this->assertSame("/public-key", Request::$requests[0]["path"], "path");
        $this->assertSame(["limit" => 10], Request::$requests[0]["query"], "query");
    }

    public function testStaleCacheIsNotUsed()
    {
        $this->setUp();
        Cache::setStarkPublicKey((new PrivateKey())->publicKey());
        $this->assertSame(self::content, $this->verify(), "verified content");
        $this->assertSame(1, count(Request::$requests), "request count");
    }

    public function testOlderKeyRemovedFromTheApiIsRejected()
    {
        $this->setUp();
        $this->verify();
        Request::$publicKeys = [$this->privateKeys[0]];
        $this->assertInvalidSignature();
    }

    public function testNoMatchFetchesOnce()
    {
        $this->setUp();
        Request::$publicKeys = [new PrivateKey(), new PrivateKey()];
        $this->assertInvalidSignature();
        $this->assertSame(1, count(Request::$requests), "request count");
    }

    public function testFetchAlsoFillsTheSingleKeyCache()
    {
        $this->setUp();
        $this->verify();
        $this->assertSame($this->privateKeys[0]->publicKey()->toPem(), Cache::getStarkPublicKey()->toPem(), "single cached key");
    }

    public function testEmptyResponseKeepsTheCachedKey()
    {
        $this->setUp();
        Cache::setStarkPublicKey($this->privateKeys[0]->publicKey());
        Request::$publicKeys = [];
        $this->assertInvalidSignature();
        $this->assertSame($this->privateKeys[0]->publicKey()->toPem(), Cache::getStarkPublicKey()->toPem(), "single cached key");
    }

    public function testEmptyPublicKeysRaises()
    {
        $this->setUp();
        Request::$publicKeys = [];
        $this->assertInvalidSignature();
    }
}

$test = new TestParse();
$test->testSignatureFromSecondKeyIsAccepted();
$test->testRequestAsksForTenKeys();
$test->testStaleCacheIsNotUsed();
$test->testOlderKeyRemovedFromTheApiIsRejected();
$test->testNoMatchFetchesOnce();
$test->testFetchAlsoFillsTheSingleKeyCache();
$test->testEmptyResponseKeepsTheCachedKey();
$test->testEmptyPublicKeysRaises();
echo "\n\nParse:\n\t- verify against every public key - OK\n";
