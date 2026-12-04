<?php

namespace Webkul\WhatsApp\Support;

use RuntimeException;

/**
 * A failure of the AI provider, with a message safe to show (never the key nor the raw body).
 */
class AiAgentException extends RuntimeException {}
