<?php

namespace StarkCore\Utils;
use Exception;
use EllipticCurve\Ecdsa;
use StarkCore\Utils\Cache;
use EllipticCurve\PublicKey;
use EllipticCurve\Signature;
use EllipticCurve\Utils\Binary;
use StarkCore\Error\InvalidSignatureError;
use StarkCore\Error\UnknownError;


class Parse
{
    public static function parseAndVerify($content, $signature, $sdkVersion, $apiVersion, $host, $resource, $user, $language, $timeout)
    {
        $content = Self::verify($content, $signature, $sdkVersion, $apiVersion, $host, $user, $language, $timeout);
        $json = json_decode($content, true);
        $entity = $json;
        if ($resource["name"] == "Event") {
            $entity = $json[API::lastName($resource["name"])];
        }

        return API::fromApiJson($resource["maker"], $entity);
    }

    public static function verify($content, $signature, $sdkVersion, $apiVersion, $host, $user, $language, $timeout)
    {
        // The sender is unauthenticated and the ECDSA library raises Exception, ValueError, TypeError or Error by DER;
        // well-formed DER of another structure, "" or null leave r and s as non-GMP, which verify cannot use.
        try {
            $signatureBytes = Binary::byteStringFromBase64($signature);
            $signature = Signature::fromDer($signatureBytes);
        } catch (Exception | \Error $e) {
            throw new InvalidSignatureError("The provided signature is not valid");
        }
        // Signature::fromDer keeps the first two elements and drops any other, so the bytes must be the library's own
        // encoding of r and s: anything else (extra elements or trailing bytes, padded integers) is not a signature.
        if (!($signature->r instanceof \GMP) || !($signature->s instanceof \GMP) || $signature->toDer() !== $signatureBytes) {
            throw new InvalidSignatureError("The provided signature is not valid");
        }

        // Fetched on every call, as before: a key is trusted only while /public-key lists it.
        $pems = self::getPublicKeyPems(
            $sdkVersion,
            $host,
            $apiVersion,
            $user,
            $language,
            $timeout
        );
        $hasUsableKey = false;
        foreach ($pems as $pem) {
            $publicKey = self::parsePublicKey($pem);
            if (is_null($publicKey)) {
                continue;
            }
            if (!$hasUsableKey) {
                Cache::setStarkPublicKey($publicKey);
                $hasUsableKey = true;
            }
            if (self::verifySignature($content, $signature, $publicKey)) {
                return $content;
            }
        }
        if (!$hasUsableKey) {
            Cache::setStarkPublicKey(null);
        }

        throw new InvalidSignatureError("The provided signature and content do not match the Stark public key");
    }

    private static function verifySignature($content, $signature, $publicKey)
    {
        return Ecdsa::verify($content, $signature, $publicKey);
    }

    private static function parsePublicKey($pem)
    {
        // The list is external and the ECDSA library raises Exception, ValueError, TypeError or Error for an unreadable
        // key (other algorithm, malformed or wrongly structured DER); one such key must not reject the others.
        try {
            $publicKey = PublicKey::fromPem($pem);
        } catch (Exception | \Error $error) {
            return null;
        }
        if ($publicKey->curve->name !== "secp256k1") {
            return null;
        }
        return $publicKey;
    }

    private static function getPublicKeyPems($sdkVersion, $host, $apiVersion, $user, $language, $timeout)
    {
        $json = Request::fetch(
            $host,
            $sdkVersion,
            $user,
            "GET",
            "/public-key",
            null,
            ["limit" => 10],
            $apiVersion,
            $language,
            $timeout
        )->json();
        if (!is_array($json["publicKeys"] ?? null)) {
            throw new UnknownError("The public key response has no publicKeys list");
        }
        $pems = [];
        foreach ($json["publicKeys"] as $item) {
            if (!is_array($item) || !isset($item["content"]) || !is_string($item["content"])) {
                continue;
            }
            $pems[] = $item["content"];
        }
        return $pems;
    }
}
