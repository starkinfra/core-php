<?php

namespace Test\ApiClient;
use Exception;
use EllipticCurve\Ecdsa;
use EllipticCurve\PublicKey;
use EllipticCurve\Signature;
use StarkCore\Key;
use StarkCore\ApiClient;
use StarkCore\Utils\Rest;
use StarkCore\Utils\StarkHost;


// Only the outgoing HTTP call is replaced: the request is built and signed for real. The wrapper cannot set
// $http_response_header, so the response has no status and the request is made with $throwError = false.
class RecordingHttps
{
    public static $requests = [];
    public $context;

    public function stream_open($path, $mode, $options, &$openedPath)
    {
        self::$requests[] = stream_context_get_options($this->context)["http"];
        return true;
    }

    public function stream_read($count)
    {
        return "";
    }

    public function stream_eof()
    {
        return true;
    }

    public function stream_stat()
    {
        return [];
    }
}


class TestApiClient
{
    private $privateKey;
    private $publicKey;

    function __construct()
    {
        [$this->privateKey, $this->publicKey] = Key::create();
    }

    public function testAccessIdWithoutWorkspace()
    {
        $this->assertSame("api-client/123", $this->exampleApiClient()->accessId());
        $this->assertSame("api-client/123", $this->exampleApiClient(["workspaceId" => null])->accessId());
        $this->assertSame("api-client/123", $this->exampleApiClient(["workspaceId" => ""])->accessId());
    }

    public function testAccessIdWithWorkspace()
    {
        $this->assertSame("api-client/123/workspace/456", $this->exampleApiClient(["workspaceId" => "456"])->accessId());
    }

    public function testReplaceReturnsNewApiClient()
    {
        $apiClient = $this->exampleApiClient(["workspaceId" => "456"]);
        $replaced = ApiClient::replace($apiClient, "789");

        $this->assertSame(true, $replaced instanceof ApiClient);
        $this->assertSame("789", $replaced->workspaceId);
        $this->assertSame($apiClient->id, $replaced->id);
        $this->assertSame($apiClient->environment, $replaced->environment);
        $this->assertSame($apiClient->pem, $replaced->pem);
        $this->assertSame("456", $apiClient->workspaceId);
    }

    public function testRequestIsSignedAsApiClient()
    {
        RecordingHttps::$requests = [];
        stream_wrapper_unregister("https");
        stream_wrapper_register("https", RecordingHttps::class);
        try {
            Rest::getRaw(
                "0.0.0",
                StarkHost::infra,
                "v2",
                $this->exampleApiClient(["workspaceId" => "456"]),
                "en-US",
                15,
                "card",
                null,
                null,
                null,
                false
            );
        } finally {
            stream_wrapper_restore("https");
        }

        $this->assertSame(1, count(RecordingHttps::$requests));
        $header = RecordingHttps::$requests[0]["header"];
        $accessId = $this->headerValue($header, "Access-Id");
        $this->assertSame("api-client/123/workspace/456", $accessId);

        $message = $accessId . ":" . $this->headerValue($header, "Access-Time") . ":";
        $signature = Signature::fromBase64($this->headerValue($header, "Access-Signature"));
        $this->assertSame(true, Ecdsa::verify($message, $signature, PublicKey::fromPem($this->publicKey)));
    }

    public function testUnknownParameterIsRejected()
    {
        $this->assertRejected(["workspace" => "456"], "unknown parameters: workspace");
    }

    public function testInvalidEnvironmentIsRejected()
    {
        $this->assertRejected(["environment" => "development"], "Select a valid environment:  production, sandbox");
    }

    private function exampleApiClient($params = [])
    {
        return new ApiClient(array_merge([
            "id" => "123",
            "environment" => "sandbox",
            "privateKey" => $this->privateKey
        ], $params));
    }

    private function headerValue($header, $name)
    {
        if (!preg_match("/^" . $name . ": (.*)\r$/m", $header, $match)) {
            throw new Exception("missing header " . $name);
        }
        return $match[1];
    }

    private function assertRejected($params, $message)
    {
        try {
            $this->exampleApiClient($params);
        } catch (Exception $error) {
            $this->assertSame($message, $error->getMessage());
            return;
        }
        throw new Exception("expected the ApiClient to be rejected with: " . $message);
    }

    private function assertSame($expected, $actual)
    {
        if ($expected === $actual) {
            return;
        }
        throw new Exception("expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

echo "\n\nApiClient:";
$tests = new TestApiClient();

echo "\n\t- Access id without workspace";
$tests->testAccessIdWithoutWorkspace();
echo " - OK";

echo "\n\t- Access id with workspace";
$tests->testAccessIdWithWorkspace();
echo " - OK";

echo "\n\t- Replace returns new ApiClient";
$tests->testReplaceReturnsNewApiClient();
echo " - OK";

echo "\n\t- Request is signed as ApiClient";
$tests->testRequestIsSignedAsApiClient();
echo " - OK";

echo "\n\t- Unknown parameter is rejected";
$tests->testUnknownParameterIsRejected();
echo " - OK";

echo "\n\t- Invalid environment is rejected";
$tests->testInvalidEnvironmentIsRejected();
echo " - OK";
