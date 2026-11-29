<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/** A login through the central login service failed. The message is for the error log, not for users. */
final class OidcException extends \RuntimeException
{
}
