<?php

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
    Tests\TestCase::class,
)->in('Feature', 'Unit');
