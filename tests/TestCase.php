<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Random IDs and times can contain any short number, so remove them before looking for one that must not be there. */
    protected function withoutIdsAndTimes(string $text): string
    {
        return preg_replace(['/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', '/\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(\.\d+)?/'], ['ID', 'TIME'], $text);
    }
}
