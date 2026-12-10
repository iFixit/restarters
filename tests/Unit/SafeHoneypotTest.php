<?php

namespace Tests\Unit;

use App\Services\SafeHoneypot;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * Runs without the database or the full app: only the encrypter is bound.
 */
class SafeHoneypotTest extends TestCase
{
    private Encrypter $encrypter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->encrypter = new Encrypter(random_bytes(32), 'aes-256-cbc');
        $app = new Container;
        $app->instance('encrypter', $this->encrypter);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    public function testIssuedTokenIsAPlainEncryptedIntegerString(): void
    {
        $hp = new SafeHoneypot;
        $token = $hp->getEncryptedTime();
        $this->assertMatchesRegularExpression('/^\d+$/', $this->encrypter->decryptString($token));
        $this->assertIsInt($hp->decryptTime($token));
    }

    public function testValidatesElapsedTime(): void
    {
        $hp = new SafeHoneypot;
        $old = $this->encrypter->encryptString((string) (time() - 10));
        $this->assertTrue($hp->validateHoneytime('my_time', $old, [5]));

        $fresh = $hp->getEncryptedTime();
        $this->assertFalse($hp->validateHoneytime('my_time', $fresh, [5]));
    }

    public function testLegacySerializedIntegerTokenStillAcceptedWithoutUnserialize(): void
    {
        $hp = new SafeHoneypot;
        // What upstream Crypt::encrypt(time()) produced.
        $legacy = $this->encrypter->encrypt(time() - 10);
        $this->assertTrue($hp->validateHoneytime('my_time', $legacy, [5]));
    }

    public function testSerializedObjectPayloadIsNeverUnserialized(): void
    {
        $hp = new SafeHoneypot;
        // A validly encrypted serialized object (harmless stdClass): must be rejected as data, not revived.
        $payload = $this->encrypter->encryptString(serialize(new \stdClass));
        $this->assertNull($hp->decryptTime($payload));
        $this->assertFalse($hp->validateHoneytime('my_time', $payload, [1]));

        // Serialized array / string variants are also rejected.
        $this->assertNull($hp->decryptTime($this->encrypter->encryptString(serialize([1]))));
        $this->assertNull($hp->decryptTime($this->encrypter->encryptString('s:3:"123";')));
    }

    public function testGarbageAndNonStringInputRejected(): void
    {
        $hp = new SafeHoneypot;
        $this->assertNull($hp->decryptTime('not-a-payload'));
        $this->assertNull($hp->decryptTime(['x']));
        $this->assertNull($hp->decryptTime(str_repeat('A', 5000)));
        $other = new Encrypter(random_bytes(32), 'aes-256-cbc');
        $this->assertNull($hp->decryptTime($other->encryptString('1')));
    }

    public function testDisabledStillShortCircuits(): void
    {
        $hp = new SafeHoneypot;
        $hp->disable();
        $this->assertTrue($hp->validateHoneytime('my_time', 'anything', [5]));
    }
}
