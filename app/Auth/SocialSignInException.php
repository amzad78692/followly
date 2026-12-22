<?php

namespace App\Auth;

use RuntimeException;

/**
 * A social sign-in that cannot go ahead. The message is shown to the person.
 */
class SocialSignInException extends RuntimeException {}
