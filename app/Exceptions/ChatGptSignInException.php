<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A ChatGPT sign-in that could not be completed. The message is written for the owner.
 */
class ChatGptSignInException extends RuntimeException {}
