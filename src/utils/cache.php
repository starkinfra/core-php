<?php

namespace StarkCore\Utils;


class Cache
{
    static private $starkPublicKey;
    static private $starkPublicKeys;

    static function getStarkPublicKey()
    {
        return self::$starkPublicKey;
    }

    static function setStarkPublicKey($publicKey)
    {
        self::$starkPublicKey = $publicKey;
    }

    static function getStarkPublicKeys()
    {
        return self::$starkPublicKeys;
    }
    
    static function setStarkPublicKeys($publicKeys)
    {
        self::$starkPublicKeys = $publicKeys;
    }
}
