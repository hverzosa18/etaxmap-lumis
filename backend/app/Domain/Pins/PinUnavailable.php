<?php

namespace App\Domain\Pins;

use RuntimeException;

/** A PIN cannot be made for a parcel; the message says why, in words the user can act on. */
final class PinUnavailable extends RuntimeException {}
