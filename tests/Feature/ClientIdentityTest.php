<?php

namespace Tests\Feature;

use App\Helpers\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 6E.3 K-4: only the trusted components supply a client identity. Controlled fixtures (documentation
 * addresses, no network): a forwarded address is believed only when Nginx marked the request as tunnel traffic
 * (GFS_ENTRY, a FastCGI variable no browser can set) AND it came from an address in TRUSTED_PROXIES. A private
 * address range is never assumed to be a proxy. The production topology itself is not verified here: see
 * docs/portal-quality-audit/23-proxy-verification-checklist.md.
 */
class ClientIdentityTest extends TestCase
{
    private const GATEWAY = '172.19.0.1';     // TRUSTED_PROXIES default (Docker gateway)

    private const VISITOR = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        config(['trustedproxy.proxies' => self::GATEWAY, 'trustedproxy.tunnel_entry' => 'cloudflare-tunnel',
            'auth.login_throttle.shared_sources' => '172.16.0.0/12']);
        Route::get('/_test/identity', fn (Request $r) => response()->json([
            'ip' => $r->ip(), 'verified' => ClientIp::verified($r), 'entry' => ClientIp::entry($r), 'secure' => $r->secure(),
        ]));
    }

    private function identity(array $server, array $headers = []): array
    {
        return $this->withServerVariables($server)->withHeaders($headers)->getJson('/_test/identity')->assertOk()->json();
    }

    private function forged(): array
    {
        return ['X-Forwarded-For' => '203.0.113.99', 'X-Real-IP' => '203.0.113.98', 'CF-Connecting-IP' => '203.0.113.97',
            'True-Client-IP' => '203.0.113.96', 'Forwarded' => 'for=203.0.113.95', 'X-Forwarded-Proto' => 'https'];
    }

    public function test_the_tunnel_through_the_trusted_proxy_supplies_the_visitor(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'],
            ['X-Forwarded-For' => self::VISITOR, 'X-Forwarded-Proto' => 'https']);

        $this->assertSame(['ip' => self::VISITOR, 'verified' => self::VISITOR, 'entry' => 'tunnel', 'secure' => true], $id);
    }

    public function test_a_spoofed_first_hop_in_the_chain_is_ignored(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'],
            ['X-Forwarded-For' => '203.0.113.99, ' . self::VISITOR]);

        $this->assertSame(self::VISITOR, $id['verified'], 'the address the proxy added, not the one the client wrote');
    }

    public function test_the_marker_from_an_address_that_is_not_a_trusted_proxy_is_not_enough(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => '172.20.0.9', 'GFS_ENTRY' => 'cloudflare-tunnel'], $this->forged());

        $this->assertSame('172.20.0.9', $id['ip']);
        $this->assertNull($id['verified'], 'a shared address, never one of the forged ones');
        $this->assertFalse($id['secure']);
    }

    public function test_lan_requests_through_the_gateway_are_one_shared_source_whatever_they_send(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'lan'], $this->forged());

        $this->assertSame(['ip' => self::GATEWAY, 'verified' => null, 'entry' => 'lan', 'secure' => false], $id);
    }

    public function test_a_browser_cannot_set_the_marker_as_a_header(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY], ['GFS-ENTRY' => 'cloudflare-tunnel', 'GFS_ENTRY' => 'cloudflare-tunnel'] + $this->forged());

        $this->assertNull($id['verified']);
        $this->assertSame('direct', $id['entry']);
    }

    public function test_private_addresses_outside_the_shared_list_are_visitors_not_proxies(): void
    {
        foreach (['192.168.1.50', '10.0.0.5', '172.15.255.1'] as $lanHost) {
            $id = $this->identity(['REMOTE_ADDR' => $lanHost, 'GFS_ENTRY' => 'cloudflare-tunnel'], $this->forged());
            $this->assertSame($lanHost, $id['verified'], "$lanHost is the peer; its forwarded headers are ignored");
        }
    }

    public function test_the_whole_private_range_is_never_trusted_as_a_proxy(): void
    {
        $this->assertSame(['172.16.0.0/12', self::GATEWAY], ClientIp::sharedSources());
        config(['trustedproxy.proxies' => null]);   // TRUSTED_PROXIES=none
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'], ['X-Forwarded-For' => self::VISITOR]);
        $this->assertNull($id['verified'], 'with no trusted proxy the tunnel visitor is not believed');
    }

    public function test_the_proxy_itself_or_a_shared_address_reported_as_visitor_is_not_a_visitor(): void
    {
        foreach ([self::GATEWAY, '172.18.0.5', 'not-an-ip'] as $reported) {
            $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'], ['X-Forwarded-For' => $reported]);
            $this->assertNull($id['verified'], "reported $reported");
        }
    }

    public function test_ipv6_visitors_are_handled_like_ipv4_ones(): void
    {
        $id = $this->identity(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'], ['X-Forwarded-For' => '2001:db8::7']);
        $this->assertSame('2001:db8::7', $id['verified']);
        $this->assertSame('2001:db8::8', $this->identity(['REMOTE_ADDR' => '2001:db8::8'])['verified']);
    }
}
