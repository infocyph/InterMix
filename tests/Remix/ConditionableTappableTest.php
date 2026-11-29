<?php

declare(strict_types=1);

use Infocyph\InterMix\Remix\ConditionableTappable;
use Infocyph\InterMix\Remix\ConditionalProxy;

/* Dummy model ---------------------------------------------------- */

final class UserStub
{
    use ConditionableTappable;

    public bool $active = false;
    public string $status = '';

    public function activate(): static
    {
        $this->active = true;
        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}

/* direct when() / unless() -------------------------------------- */
it('when() executes only on truthy', function () {
    $u = new UserStub();
    $u->when(true, fn (UserStub $m): UserStub => $m->activate());
    expect($u->active)->toBeTrue();
});

it('unless() executes only on falsy', function () {
    $u = new UserStub();
    $u->unless(false, fn (UserStub $m): UserStub => $m->activate());
    expect($u->active)->toBeTrue();
});

/* zero-argument proxy capture ------------------------------------ */
it('proxy captures property for condition', function (string $property, bool|string $value) {
    $u = new UserStub();
    $u->{$property} = $value;
    $proxy = testRequireInstance($u->when(), ConditionalProxy::class);
    $captured = testRequireInstance($proxy->{$property}, ConditionalProxy::class);
    expect($captured->__call('activate', []))->toBe($u);
})->with([['active', true], ['status', 'ready']]);

it('proxy captures method for condition', function (string $property, bool|string $value, bool|string $initial) {
    $u = new UserStub();
    $proxy = testRequireInstance($u->when(), ConditionalProxy::class);
    $captured = testRequireInstance($proxy->__call('isActive', []), ConditionalProxy::class);
    $captured->{$property} = $value;
    expect($u->{$property})->toBe($initial);

    $u->activate();
    $active = testRequireInstance($u->when(), ConditionalProxy::class);
    $active = testRequireInstance($active->__call('isActive', []), ConditionalProxy::class);
    $active->{$property} = $value;
    expect($u->{$property})->toBe($value);
})->with([['status', 'ok', ''], ['active', false, false]]);
