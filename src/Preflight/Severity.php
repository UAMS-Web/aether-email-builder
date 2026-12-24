<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Preflight;

/**
 * How much a preflight finding holds a campaign back.
 */
enum Severity: string
{
    // The campaign cannot be sent until it is fixed
    case Blocker = 'blocker';

    // The campaign can be sent, and the editor is told why it may not land well
    case Warning = 'warning';
}
