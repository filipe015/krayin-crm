<?php

namespace Webkul\WhatsApp\Channels\Ads;

use RuntimeException;

/**
 * Meta refused or did not answer. The message is safe to show and store: it never carries the token.
 */
final class MetaAdsException extends RuntimeException {}
