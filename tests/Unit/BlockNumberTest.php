<?php

declare(strict_types=1);

use UAMSWeb\Aether\EmailBuilder\Compiler\BlockNumber;

/**
 * A message counts blocks from 1, as the editor who reads it does.
 *
 * @command  vendor/bin/pest tests/Unit/BlockNumberTest.php
 */
it('counts blocks from one, and keeps a key that is not a number', function (int|string $position, string $number): void {
    expect(BlockNumber::of($position))->toBe($number)
        ->and(BlockNumber::label($position))->toBe('Block '.$number);
})->with([
    'the first block' => [0, '1'],
    'the tenth block' => [9, '10'],
    'a named key' => ['intro', 'intro'],
]);
