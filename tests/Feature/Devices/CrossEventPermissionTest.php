<?php

namespace Tests\Feature;

use App\Helpers\FixometerFile;
use App\Models\Device;
use App\Models\Group;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroups;
use App\Models\Xref;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Someone who can edit devices on one event must not be able to touch devices on another group's event.
 */
class CrossEventPermissionTest extends TestCase
{
    private $victimDevice;
    private $victimEvent;
    private $attackerEvent;

    protected function setUp(): void
    {
        parent::setUp();

        // The victim hosts a group with an event and a device.
        $victim = User::factory()->host()->create();
        $this->victimEvent = $this->eventHostedBy($victim);
        $this->actingAs($victim);
        $this->victimDevice = $this->createDevice($this->victimEvent, 'misc');

        // The attacker hosts a group of their own, with its own event.
        $attacker = User::factory()->host()->create();
        $this->attackerEvent = $this->eventHostedBy($attacker);
        $this->actingAs($attacker);
    }

    public function testCannotEditDeviceOnAnotherEventByNamingOwnEvent(): void
    {
        $atts = $this->getDevice($this->victimDevice);
        $atts['category'] = $atts['category']['id'];
        $atts['problem'] = 'Overwritten';
        $atts['eventid'] = $this->attackerEvent;

        try {
            $this->patch("/api/v2/devices/{$this->victimDevice}", $atts);
            $this->fail('Expected a 403');
        } catch (HttpException $e) {
            $this->assertEquals(403, $e->getStatusCode());
        }

        $device = Device::findOrFail($this->victimDevice);
        $this->assertEquals($this->victimEvent, $device->event);
        $this->assertNotEquals('Overwritten', $device->problem);
    }

    public function testCanStillEditOwnDevice(): void
    {
        $iddevices = $this->createDevice($this->attackerEvent, 'misc');

        $atts = $this->getDevice($iddevices);
        $atts['category'] = $atts['category']['id'];
        $atts['problem'] = 'Edited';

        $this->patch("/api/v2/devices/$iddevices", $atts)->assertSuccessful();
        $this->assertEquals('Edited', Device::findOrFail($iddevices)->problem);
    }

    public function testCannotUploadImageToAnotherEventsDevice(): void
    {
        $this->expectException(HttpException::class);
        $this->json('POST', '/device/image-upload/' . $this->victimDevice, []);
    }

    public function testCannotDeleteImageOnAnotherEventsDevice(): void
    {
        $idxref = $this->addImageToDevice($this->victimDevice);

        // Naming the victim's device directly is refused.
        $this->get('/device/image/delete/' . $this->victimDevice . '/' . $idxref)
            ->assertSessionHas('message', __('devices.image_delete_error'));

        // So is naming a device the attacker can edit alongside the victim's photo.
        $own = $this->createDevice($this->attackerEvent, 'misc');
        $this->get('/device/image/delete/' . $own . '/' . $idxref)
            ->assertSessionHas('message', __('devices.image_delete_error'));

        // And so is the draft-device path.
        $this->get('/device/image/delete/0/' . $idxref)
            ->assertSessionHas('message', __('devices.image_delete_error'));

        $this->assertTrue(Xref::where('idxref', $idxref)->exists());
    }

    private function eventHostedBy(User $host)
    {
        $group = Group::factory()->create(['approved' => true]);
        UserGroups::create([
            'user' => $host->id,
            'group' => $group->idgroups,
            'status' => 1,
            'role' => Role::HOST,
        ]);

        return Party::factory()->create(['group' => $group->idgroups])->idevents;
    }

    private function addImageToDevice($iddevices)
    {
        Storage::fake('avatars');
        FixometerFile::$uploadTesting = true;
        $tmp = sys_get_temp_dir() . '/UT-' . uniqid() . '.jpg';
        file_put_contents($tmp, file_get_contents(public_path() . '/images/community.jpg'));

        $_FILES = [
            'file' => [
                'error' => "0",
                'name' => basename($tmp),
                'size' => 123,
                'tmp_name' => [$tmp],
                'type' => 'image/jpg',
            ],
        ];

        $file = new FixometerFile;
        $file->upload('file', 'image', $iddevices, env('TBL_DEVICES'), true, false, true);
        $_FILES = [];

        $images = $file->findImages(env('TBL_DEVICES'), $iddevices);
        $this->assertCount(1, $images);

        return $images[0]->idxref;
    }
}
