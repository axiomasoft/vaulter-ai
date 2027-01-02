<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;
use Vaulter\Ai\Core\Workspace\Wakeup\WakeupChannel;
use Vaulter\Ai\Tests\Support\LaravelAiTestCase;
use Vaulter\Ai\Tests\Support\TestActor;

final class WakeupChannelTest extends LaravelAiTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('vaulter-ai.chat.wakeup_transport', 'reverb');
        $app['config']->set('broadcasting.default', 'null');
    }

    public function test_only_the_scoped_owner_can_join_the_matching_session_channel(): void
    {
        $handler = Broadcast::getChannels()->get('vaulter_ai_{digest}');
        self::assertSame(WakeupChannel::class, $handler);

        $owner = new CallContext('tenant', 'project', 'owner');
        $chat = app(ChatWorkspace::class);
        $session = $chat->open($owner);
        $digest = substr(WakeupChannel::forSession(app(OfficeDatabase::class), $session), strlen('vaulter_ai_'));
        $user = new TestActor;
        $request = app(Request::class);
        $request->setUserResolver(static fn () => $user);
        $resolver = new class implements CallContextResolver
        {
            public ?CallContext $context = null;

            public function resolve(Request $request): ?CallContext
            {
                return $this->context;
            }
        };
        app()->instance(CallContextResolver::class, $resolver);
        $channel = app($handler);
        $request->merge(['session_id' => $session]);
        self::assertFalse($channel->join($user, $digest));
        $resolver->context = $owner;
        self::assertFalse($channel->join(null, $digest));
        self::assertTrue($channel->join($user, $digest));
        self::assertFalse($channel->join($user, str_repeat('0', 48)));
        foreach ([
            new CallContext('tenant', 'project', 'other'),
            new CallContext('other', 'project', 'owner'),
            new CallContext('tenant', 'other', 'owner'),
        ] as $context) {
            $resolver->context = $context;
            self::assertFalse($channel->join($user, $digest));
        }
        $resolver->context = $owner;
        $request->merge(['session_id' => null]);
        self::assertFalse($channel->join($user, $digest));
    }
}
