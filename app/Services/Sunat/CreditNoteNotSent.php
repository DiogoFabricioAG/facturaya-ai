<?php

namespace App\Services\Sunat;

use RuntimeException;

/** The note could not be prepared (certificate, credentials, XML): SUNAT never received it. */
final class CreditNoteNotSent extends RuntimeException {}
