<?php

namespace App\Services\Kitchen\Monitor;

use RuntimeException;

/** A setting changed after the form was shown; nothing was written. */
final class StaleSetting extends RuntimeException
{
}
