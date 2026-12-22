<?php

require_once("vendor/autoload.php");
require_once("utils/user.php");

echo "\n\nStarting tests\n";

include_once("testApi.php");
include_once("testUtf8.php");
include_once("testApiClient.php");
include_once("testRestGet.php");
include_once("testRestRaw.php");
include_once("testPatchMulti.php");
passthru(PHP_BINARY . " " . escapeshellarg(__DIR__ . "/testParse.php"), $parseExitCode);
if ($parseExitCode != 0) {
    exit($parseExitCode);
}

echo "\n\nAll tests concluded\n\n";
