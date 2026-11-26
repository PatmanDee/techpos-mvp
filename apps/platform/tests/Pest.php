<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test case binding
|--------------------------------------------------------------------------
|
| Feature tests boot Laravel and run against PostgreSQL (techpos_test),
| rebuilt by RefreshDatabase. Unit tests are plain PHP: the money kernel
| must be testable without the framework or a database.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');
