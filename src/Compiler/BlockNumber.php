<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Compiler;

/**
 * The number a message gives a block, counted from 1 as a person counts.
 *
 * The code keeps a block's position from 0; every message to an editor goes through here.
 */
final class BlockNumber
{
    /**
     * A block's name at the start of a message, such as `Block 1`.
     *
     * @param  int|string  $position  The block's position, from 0.
     */
    public static function label(int|string $position): string
    {
        return 'Block '.self::of($position);
    }

    /**
     * A block's number within a message.
     *
     * @param  int|string  $position  The block's position, from 0. A key that is not a number stays as it is.
     */
    public static function of(int|string $position): string
    {
        return is_int($position) ? (string) ($position + 1) : $position;
    }
}
