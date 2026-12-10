<?php

namespace App\Modules\Bills\Gateway;

use RuntimeException;

/** No answer from the biller (timeout, network): the payment's outcome is unknown. */
class BillerUnavailable extends RuntimeException {}
