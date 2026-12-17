<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Takes the place of the mailer for one mail and sends nothing.
 */
final class SilentMailer extends PHPMailer
{
    public function __construct(private readonly PHPMailer $original)
    {
        parent::__construct(true);
    }

    public function send(): bool
    {
        $GLOBALS['phpmailer'] = $this->original;

        return true;
    }
}
