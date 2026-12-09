<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The campaign stopped being a draft (started or canceled meanwhile): its audience is frozen.
 */
final class CampaignNotDraft extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct(trans('whatsapp::app.campaigns.errors.not_draft'));
    }
}
