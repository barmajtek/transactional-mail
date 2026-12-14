<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\RemoteReadinessReport;

interface RemoteReadinessProbe
{
    public function check(ProviderProfile $profile, string $senderAddress): RemoteReadinessReport;
}
