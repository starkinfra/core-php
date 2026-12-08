<?php

namespace StarkCore\Utils;


class Cache
{
    static private $starkPublicKeys;

    static function getStarkPublicKeys()
    {
        return self::$starkPublicKeys;
    }
    
    static function setStarkPublicKeys($publicKeys)
    {
        self::$starkPublicKeys = $publicKeys;
    }
}
