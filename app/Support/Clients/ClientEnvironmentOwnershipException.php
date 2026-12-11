<?php

namespace App\Support\Clients;

use RuntimeException;

/** Ownership diagnostics contain key names, never their environment values. */
final class ClientEnvironmentOwnershipException extends RuntimeException {}
