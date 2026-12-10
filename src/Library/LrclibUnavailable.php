<?php

namespace App\Library;

/**
 * LRCLIB couldn't be reached, or refused the request (e.g. too many requests): try again on a later scan.
 */
final class LrclibUnavailable extends \RuntimeException
{
}
