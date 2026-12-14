<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Contracts;

use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;

interface HttpClient
{
    public function send(HttpRequest $request): HttpResponse;
}
