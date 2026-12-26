<?php

namespace STS\Postmaster\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use STS\Postmaster\Facades\Postmaster;
use STS\Postmaster\Models\EmailAddress;
use STS\Postmaster\Models\EmailMessage;
use STS\Postmaster\Tests\Stubs\FakeSync;

class SuppressionSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        $app['config']->set('postmaster.persistence.enabled', true);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        $app['config']->set('mail.default', 'array');

        // Use a single fake provider for the reconciliation tests instead
        // of the five real providers (whose SDKs aren't installed).
        $app['config']->set('postmaster.providers', [
            'fake' => [
                'adapter' => \STS\Postmaster\Providers\Postmark\Adapter::class,
                'auth'    => 'basic',
                'sync'    => FakeSync::class,
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        FakeSync::reset();
    }

    public function testPostmasterSyncLookupIsCaseInsensitive()
    {
        // The providers JSON column on email_addresses stores the canonical
        // product name ("Postmark", "SendGrid"); the config keys are
        // lowercase identifiers. Postmaster::sync() must accept either, or
        // unsuppress() can't find the sync class for a recorded provider.
        $pm = app(\STS\Postmaster\Postmaster::class);

        $this->assertInstanceOf(FakeSync::class, $pm->sync('fake'));
        $this->assertInstanceOf(FakeSync::class, $pm->sync('Fake'));
        $this->assertInstanceOf(FakeSync::class, $pm->sync('FAKE'));
        $this->assertNull($pm->sync('nonexistent'));
    }

    public function testSyncAddsProviderSuppressionsToTheLocalTable()
    {
        FakeSync::$remote = [
            'alice@example.com' => EmailAddress::REASON_BOUNCED,
            'bob@example.com'   => EmailAddress::REASON_COMPLAINED,
        ];

        $this->artisan('postmaster:sync')->assertSuccessful();

        $alice = EmailAddress::where('address', 'alice@example.com')->first();
        $bob   = EmailAddress::where('address', 'bob@example.com')->first();

        $this->assertTrue($alice->isSuppressed());
        $this->assertSame(EmailAddress::REASON_BOUNCED, $alice->reason);
        $this->assertTrue($bob->isSuppressed());
        $this->assertSame(EmailAddress::REASON_COMPLAINED, $bob->reason);
    }

    public function testSyncNamesProvidersWhoseAdaptersNeedAWebhookPayload()
    {
        // Mailgun's and SES's adapters unwrap the payload in their constructors.
        config(['postmaster.providers' => [
            'mailgun' => ['adapter' => \STS\Postmaster\Providers\Mailgun\Adapter::class, 'auth' => 'basic', 'sync' => FakeSync::class],
            'ses'     => ['adapter' => \STS\Postmaster\Providers\Ses\Adapter::class, 'auth' => 'basic', 'sync' => FakeSync::class],
        ]]);
        $this->app->forgetInstance('postmaster');
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];

        $this->artisan('postmaster:sync', ['--provider' => 'mailgun'])->assertSuccessful();
        $this->artisan('postmaster:sync', ['--provider' => 'ses'])->assertSuccessful();

        $this->assertSame(['Mailgun', 'SES'], EmailAddress::where('address', 'alice@example.com')->first()->providers);
    }

    public function testSyncRecordsTheSameProviderNameAsWebhooks()
    {
        // Webhooks record the adapter's product name; sync must not add the
        // lowercase config key alongside it.
        $webhooked = EmailAddress::create([
            'address'       => 'alice@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_BOUNCED,
            'suppressed_at' => now(),
            'providers'     => ['Postmark'],
        ]);
        FakeSync::$remote = [
            'alice@example.com' => EmailAddress::REASON_BOUNCED,
            'bob@example.com'   => EmailAddress::REASON_BOUNCED,
        ];

        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertSame(['Postmark'], $webhooked->fresh()->providers);
        $this->assertSame(['Postmark'], EmailAddress::where('address', 'bob@example.com')->first()->providers);

        FakeSync::$remote = [];
        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertFalse($webhooked->fresh()->isSuppressed());
    }

    public function testSyncClearsLocalAutomaticSuppressionsTheProviderNoLongerHolds()
    {
        // Alice was suppressed locally via a webhook bounce. The provider's
        // admin has since unsuppressed her in their dashboard — sync should
        // pick that up and clear her local row too.
        $alice = EmailAddress::create([
            'address'       => 'alice@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_BOUNCED,
            'suppressed_at' => now()->subDays(5),
        ]);

        FakeSync::$remote = []; // provider lists nothing

        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertSame(EmailAddress::STATUS_ACTIVE, $alice->fresh()->status);
    }

    public function testSyncNeverAutoClearsManualSuppressions()
    {
        // An admin manually suppressed bob — for a reason the provider
        // doesn't know about. Sync must leave that row alone.
        $bob = EmailAddress::create([
            'address'       => 'bob@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_MANUAL,
            'suppressed_at' => now()->subDays(5),
        ]);

        FakeSync::$remote = [];

        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertTrue($bob->fresh()->isSuppressed());
        $this->assertSame(EmailAddress::REASON_MANUAL, $bob->fresh()->reason);
    }

    public function testSyncDryRunReportsButDoesNotWrite()
    {
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];

        $this->artisan('postmaster:sync', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, EmailAddress::count());
    }

    public function testSyncRejectsAnUnknownProvider()
    {
        $this->artisan('postmaster:sync', ['--provider' => 'sendgird'])
            ->assertFailed()
            ->expectsOutputToContain('Unknown provider "sendgird"');
    }

    public function testSyncSkipsProvidersThatReportUnavailable()
    {
        FakeSync::$available = false;
        FakeSync::$remote    = ['alice@example.com' => EmailAddress::REASON_BOUNCED];

        $this->artisan('postmaster:sync', ['--provider' => 'fake'])
            ->expectsOutputToContain('skipped')
            ->assertSuccessful();

        $this->assertSame(0, EmailAddress::count());
    }

    /** Configure providers under their real names and setup profiles, all backed by FakeSync. */
    protected function useProviders(string ...$names): void
    {
        $shipped = (require __DIR__.'/../config/postmaster.php')['providers'];

        config(['postmaster.providers' => array_map(
            fn (array $provider) => ['sync' => FakeSync::class] + $provider,
            array_intersect_key($shipped, array_flip($names)),
        )]);
        $this->app->forgetInstance('postmaster');
    }

    public function testSyncLeavesOutProvidersThatAreNotSetUp()
    {
        $this->useProviders('sendgrid', 'postmark');
        FakeSync::$available = false;
        config(['mail.default' => 'postmark', 'mail.mailers.postmark' => ['transport' => 'postmark']]);

        // Postmark can't sync either, but the app sends through it.
        $this->artisan('postmaster:sync')
            ->expectsOutputToContain('postmark')
            ->doesntExpectOutputToContain('sendgrid')
            ->assertSuccessful();
    }

    public function testSyncCoversEveryProviderThatIsReady()
    {
        $this->useProviders('sendgrid', 'postmark');
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];
        config(['mail.default' => 'postmark', 'mail.mailers.postmark' => ['transport' => 'postmark']]);

        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertSame(['SendGrid', 'Postmark'], EmailAddress::first()->providers);
    }

    public function testSyncSaysSoWhenNothingIsSetUp()
    {
        FakeSync::$available = false;

        $this->artisan('postmaster:sync')
            ->expectsOutputToContain('No providers are set up to sync')
            ->assertSuccessful();
    }

    public function testSyncLeavesSesAloneWhenTheAppDoesNotSendThroughIt()
    {
        // The AWS SDK and key are there for S3, and Laravel's stock config
        // defines a ses mailer in every app.
        $this->useProviders('ses');
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];
        config(['mail.mailers.ses' => ['transport' => 'ses'], 'services.ses.key' => 'AKIA']);

        $this->artisan('postmaster:sync')->assertSuccessful();
        $this->assertSame(0, EmailAddress::count());

        $this->artisan('postmaster:sync', ['--provider' => 'ses'])->assertSuccessful();
        $this->assertSame(1, EmailAddress::count());
    }

    public function testSyncIncludesSesWhenItIsInTheDefaultMailersChain()
    {
        $this->useProviders('ses');
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];
        config([
            'mail.default'          => 'failover',
            'mail.mailers.failover' => ['transport' => 'failover', 'mailers' => ['log', 'ses']],
            'mail.mailers.ses'      => ['transport' => 'ses'],
        ]);

        $this->artisan('postmaster:sync')->assertSuccessful();

        $this->assertSame(1, EmailAddress::count());
    }

    public function testSyncIncludesSesWhenAnotherMailerSentThroughItRecently()
    {
        $this->useProviders('ses');
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];
        config(['mail.mailers.bulk' => ['transport' => 'ses']]);

        $message = EmailMessage::create(['provider_message_id' => 'abc', 'mailer' => 'bulk', 'status' => 'sent']);
        $message->forceFill(['created_at' => now()->subDays(45)])->save();

        $this->artisan('postmaster:sync')->assertSuccessful();
        $this->assertSame(0, EmailAddress::count());

        $message->forceFill(['created_at' => now()->subDays(5)])->save();

        $this->artisan('postmaster:sync')->assertSuccessful();
        $this->assertSame(1, EmailAddress::count());
    }

    public function testSyncExplainsThatResendHasNoListToSync()
    {
        $this->useProviders('resend');
        FakeSync::$available = false;
        config(['mail.default' => 'resend', 'mail.mailers.resend' => ['transport' => 'resend']]);

        $this->artisan('postmaster:sync')
            ->expectsOutputToContain('no suppression list API')
            ->assertSuccessful();
    }

    public function testPostmasterUnsuppressAlsoCallsTheProviderSync()
    {
        // Pre-existing suppression in the local table — with the provider
        // recorded on the row, so unsuppress knows where to forward.
        EmailAddress::create([
            'address'       => 'alice@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_BOUNCED,
            'providers'     => ['fake'],
            'suppressed_at' => now(),
        ]);

        $result = Postmaster::unsuppress('Alice@Example.com');

        // Local row lifted.
        $this->assertSame(EmailAddress::STATUS_ACTIVE, EmailAddress::first()->status);

        // Provider's API was called too, with the lowercased address.
        $this->assertSame(['alice@example.com'], FakeSync::$unsuppressed);

        // The result reports which providers were cleared and which need
        // manual cleanup — the dashboard's flash message uses this.
        $this->assertSame(['fake'], $result['cleared']);
        $this->assertSame([], $result['manual']);
    }

    public function testPostmasterSuppressLogsAnAddressActivityEntry()
    {
        Postmaster::suppress('alice@example.com');

        $address = EmailAddress::first();
        $activity = $address->activity()->latest('id')->first();

        $this->assertNotNull($activity);
        $this->assertSame(\STS\Postmaster\Models\EmailActivity::STATUS_SUPPRESSED, $activity->status);
        $this->assertSame(EmailAddress::REASON_MANUAL, $activity->reason);
        $this->assertNull($activity->email_message_id);
    }

    public function testPostmasterUnsuppressLogsAnAddressActivityEntry()
    {
        EmailAddress::create([
            'address'       => 'alice@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_BOUNCED,
            'providers'     => ['fake'],
            'suppressed_at' => now(),
        ]);

        Postmaster::unsuppress('alice@example.com');

        $address = EmailAddress::first();
        $activity = $address->activity()->latest('id')->first();

        $this->assertNotNull($activity);
        $this->assertSame(\STS\Postmaster\Models\EmailActivity::STATUS_UNSUPPRESSED, $activity->status);
        $this->assertNull($activity->email_message_id);
        $this->assertSame((int) $address->getKey(), (int) $activity->email_address_id);
    }

    public function testSyncLogsAnAddressActivityEntryWhenAddingASuppression()
    {
        FakeSync::$remote = ['alice@example.com' => EmailAddress::REASON_BOUNCED];

        $this->artisan('postmaster:sync')->assertSuccessful();

        $activity = EmailAddress::first()->activity()->latest('id')->first();

        $this->assertNotNull($activity);
        $this->assertSame(\STS\Postmaster\Models\EmailActivity::STATUS_SUPPRESSED, $activity->status);
        $this->assertSame(EmailAddress::REASON_BOUNCED, $activity->reason);
        // The fake provider uses the Postmark adapter.
        $this->assertSame('Postmark', $activity->provider);
    }

    public function testUnsuppressReportsProvidersThatNeedManualCleanup()
    {
        FakeSync::$available = false;

        EmailAddress::create([
            'address'       => 'alice@example.com',
            'status'        => EmailAddress::STATUS_SUPPRESSED,
            'reason'        => EmailAddress::REASON_BOUNCED,
            'providers'     => ['fake'],
            'suppressed_at' => now(),
        ]);

        $result = Postmaster::unsuppress('alice@example.com');

        $this->assertSame(EmailAddress::STATUS_ACTIVE, EmailAddress::first()->status);
        $this->assertSame([], $result['cleared']);
        $this->assertSame(['fake'], $result['manual']);
    }
}
