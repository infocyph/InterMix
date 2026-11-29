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
it('proxy captures property for condition', function () {
    $u = new UserStub();
    $u->active = true;
    $proxy = testRequireInstance($u->when(), ConditionalProxy::class);
    $captured = testRequireInstance($proxy->__get('active'), ConditionalProxy::class);
    expect($captured->__call('activate', []))->toBe($u);
});

it('proxy captures method for condition', function () {
    $u = new UserStub();
    $proxy = testRequireInstance($u->when(), ConditionalProxy::class);
    $captured = testRequireInstance($proxy->__call('isActive', []), ConditionalProxy::class);
    $captured->__set('status', 'ok');
    expect($u->status)->toBe('');       // isActive()==false so branch skipped

    $u->activate();
    $active = testRequireInstance($u->when(), ConditionalProxy::class);
    $active = testRequireInstance($active->__call('isActive', []), ConditionalProxy::class);
    $active->__set('status', 'ok');
    expect($u->status)->toBe('ok');
});
