<?php

namespace Illuminate\Tests\Integration\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Tests\Integration\Database\DatabaseTestCase;
use Orchestra\Testbench\Attributes\WithMigration;

#[WithMigration]
#[WithMigration('queue')]
final class JobEncryptionTest extends DatabaseTestCase
{
    use DatabaseMigrations;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', Str::random(32));
        $app['config']->set('queue.default', 'database');
    }

    protected function tearDown(): void
    {
        JobEncryptionTestEncryptedJob::$ran = false;
        JobEncryptionTestEncryptedJob::$receivedToken = null;
        JobEncryptionTestNonEncryptedJob::$ran = false;

        parent::tearDown();
    }

    public function testEncryptedJobPayloadIsStoredEncrypted(): void
    {
        Bus::dispatch(new JobEncryptionTestEncryptedJob);

        $this->assertNotEmpty(
            decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );
    }

    public function testNonEncryptedJobPayloadIsStoredRaw(): void
    {
        Bus::dispatch(new JobEncryptionTestNonEncryptedJob);

        $this->expectExceptionObject(new DecryptException('The payload is invalid'));

        $this->assertInstanceOf(JobEncryptionTestNonEncryptedJob::class,
            unserialize(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );

        decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command);
    }

    public function testQueueCanProcessEncryptedJob(): void
    {
        Bus::dispatch(new JobEncryptionTestEncryptedJob);

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestEncryptedJob::$ran);
    }

    public function testQueueCanProcessUnEncryptedJob(): void
    {
        Bus::dispatch(new JobEncryptionTestNonEncryptedJob);

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestNonEncryptedJob::$ran);
    }

    public function testChainedEncryptedJobIsNotStoredInPlainTextInPlainParentPayload(): void
    {
        Bus::dispatch(
            (new JobEncryptionTestNonEncryptedJob)
                ->chain([new JobEncryptionTestEncryptedJob('chained-secret-token')])
        );

        $this->assertStringNotContainsString(
            'chained-secret-token',
            DB::table('jobs')->first()->payload
        );

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestNonEncryptedJob::$ran);
        $this->assertSame(1, DB::table('jobs')->count());

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestEncryptedJob::$ran);
        $this->assertSame('chained-secret-token', JobEncryptionTestEncryptedJob::$receivedToken);
    }

    public function testEncryptedBroadcastEventPayloadIsStoredEncrypted(): void
    {
        event(new JobEncryptionTestEncryptedBroadcastEvent);

        $this->assertNotEmpty(
            decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );
    }

    public function testEncryptedBroadcastNotificationPayloadIsStoredEncrypted(): void
    {
        (new AnonymousNotifiable)->notify(new JobEncryptionTestEncryptedNotification);

        $this->assertNotEmpty(
            decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );
    }
}

class JobEncryptionTestEncryptedJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, Queueable;

    public static $ran = false;

    public static $receivedToken = null;

    public function __construct(public $token = null)
    {
    }

    public function handle(): void
    {
        static::$ran = true;
        static::$receivedToken = $this->token;
    }
}

class JobEncryptionTestNonEncryptedJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public static $ran = false;

    public function handle(): void
    {
        static::$ran = true;
    }
}

class JobEncryptionTestEncryptedBroadcastEvent implements ShouldBroadcast, ShouldBeEncrypted
{
    public function broadcastOn(): array
    {
        return [];
    }
}

class JobEncryptionTestEncryptedNotification extends Notification implements ShouldBeEncrypted
{
    public function via(): array
    {
        return ['broadcast'];
    }

    public function toArray(): array
    {
        return [];
    }
}
