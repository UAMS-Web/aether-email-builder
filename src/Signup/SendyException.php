<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\EmailBuilder\Signup;

use RuntimeException;

/**
 * Sendy could not be reached, or refused a request. The message never carries a subscriber's address.
 */
final class SendyException extends RuntimeException {}
