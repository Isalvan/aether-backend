<?php

use Tests\TestCase;

require_once __DIR__.'/Support/FlowtTesting.php';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure provided below will be used to bind a service to the
| testing container before each test.
|
*/

uses(
    TestCase::class,
)->in('Feature', 'Unit');
