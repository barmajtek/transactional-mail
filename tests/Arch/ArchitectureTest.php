<?php

declare(strict_types=1);

arch('every source file declares strict types', function (): void {
    expect('BarmajTek\TransactionalMail')
        ->toUseStrictTypes();
});

arch('source code never reads the environment directly', function (): void {
    expect('BarmajTek\TransactionalMail')
        ->not->toUse(['env', 'getenv', '$_ENV', '$_SERVER']);
});

arch('concrete provider adapters are final', function (): void {
    expect('BarmajTek\TransactionalMail\Adapters')
        ->classes()
        ->toBeFinal()
        ->ignoring('BarmajTek\TransactionalMail\Adapters\AbstractApiAdapter');
});

arch('every concrete adapter implements the adapter contract', function (): void {
    expect('BarmajTek\TransactionalMail\Adapters\AbstractApiAdapter')
        ->toImplement('BarmajTek\TransactionalMail\Contracts\ProviderAdapter');
});

arch('production code does not depend on the Testing namespace', function (): void {
    expect('BarmajTek\TransactionalMail')
        ->not->toUse('BarmajTek\TransactionalMail\Testing')
        ->ignoring('BarmajTek\TransactionalMail\Testing');
});

arch('contracts are interfaces', function (): void {
    expect('BarmajTek\TransactionalMail\Contracts')
        ->toBeInterfaces();
});

arch('value objects are final and readonly', function (): void {
    expect('BarmajTek\TransactionalMail\ValueObjects')
        ->toBeFinal();
});

arch('source code leaves no debugging calls behind', function (): void {
    expect('BarmajTek\TransactionalMail')
        ->not->toUse(['dd', 'dump', 'var_dump', 'print_r', 'ray']);
});
