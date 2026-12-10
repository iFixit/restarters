<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Network;
use App\Models\Party;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroups;
use Carbon\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Hosting one group must not let someone create events in another group.
 */
class CreateEventPermissionTest extends TestCase
{
    public function testHostCannotCreateEventInAnotherGroup(): void
    {
        $victimGroup = $this->groupHostedBy(User::factory()->host()->create());

        $attacker = $this->createUserWithToken(Role::HOST);
        $this->groupHostedBy($attacker);
        $this->actingAs($attacker);

        try {
            $this->postEvent($attacker, $victimGroup);
            $this->fail('Expected a 403');
        } catch (HttpException $e) {
            $this->assertEquals(403, $e->getStatusCode());
        }

        $this->assertEquals(0, Party::where('group', $victimGroup)->count());
    }

    public function testHostCanCreateEventInOwnGroup(): void
    {
        $host = $this->createUserWithToken(Role::HOST);
        $group = $this->groupHostedBy($host);
        $this->actingAs($host);

        $this->postEvent($host, $group)->assertSuccessful();
    }

    public function testNetworkCoordinatorOnlyInOwnNetwork(): void
    {
        $host = User::factory()->host()->create();
        $inNetwork = $this->groupHostedBy($host);
        $outOfNetwork = $this->groupHostedBy($host);

        $network = Network::factory()->create();
        $network->addGroup(Group::findOrFail($inNetwork));

        $coordinator = $this->createUserWithToken(Role::NETWORK_COORDINATOR);
        $network->addCoordinator($coordinator);
        $this->actingAs($coordinator);

        $this->postEvent($coordinator, $inNetwork)->assertSuccessful();

        $this->expectException(HttpException::class);
        $this->postEvent($coordinator, $outOfNetwork);
    }

    public function testAdminCanCreateEventInAnyGroup(): void
    {
        $group = $this->groupHostedBy(User::factory()->host()->create());

        $admin = $this->createUserWithToken(Role::ADMINISTRATOR);
        $this->actingAs($admin);

        $this->postEvent($admin, $group)->assertSuccessful();
    }

    private function groupHostedBy(User $host)
    {
        $group = Group::factory()->create(['approved' => true]);
        UserGroups::create([
            'user' => $host->id,
            'group' => $group->idgroups,
            'status' => 1,
            'role' => Role::HOST,
        ]);

        return $group->idgroups;
    }

    private function postEvent(User $user, $idgroups)
    {
        $attributes = Party::factory()->raw();
        $start = Carbon::parse('tomorrow')->setTimezone('UTC');

        // Online, so the request needs no geocoding.
        return $this->post('/api/v2/events?api_token=' . $user->api_token, [
            'groupid' => $idgroups,
            'start' => $start->toIso8601String(),
            'end' => $start->copy()->addHours(2)->toIso8601String(),
            'title' => $attributes['venue'],
            'online' => true,
            'link' => 'https://example.com/meeting',
            'description' => $attributes['free_text'],
            'timezone' => 'Europe/London',
        ]);
    }
}
