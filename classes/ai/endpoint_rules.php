<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The rule an OpenAI-compatible endpoint must pass before a request carries an API key to it.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\ai;

/**
 * Checks that an endpoint is HTTPS and on the public internet (protection against SSRF).
 *
 * Shared by the generator, which applies it to every request, and by endpoint_check, which applies it when an
 * endpoint is saved, so that a value a request would refuse is refused when it is typed instead.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait endpoint_rules {
    /**
     * Returns true only if the URL is safe to use as an external AI endpoint.
     *
     * Enforces HTTPS and blocks loopback, link-local, and RFC-1918 private addresses
     * to prevent Server-Side Request Forgery (SSRF) via teacher-configured endpoints.
     *
     * @param string $url The URL to validate.
     * @return bool True if safe; false otherwise.
     */
    private function is_safe_url(string $url): bool {
        $parsed = parse_url($url);
        if (!$parsed || ($parsed['scheme'] ?? '') !== 'https') {
            return false;
        }
        // An IPv6 literal comes out of parse_url() wrapped in brackets, which filter_var() rejects.
        $host = trim($parsed['host'] ?? '', '[]');
        if (empty($host)) {
            return false;
        }
        if (in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if ($ip !== false) {
            // Block private and reserved IP ranges (RFC-1918, loopback, link-local, etc.).
            $ispublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($ispublic === false || $this->is_special_purpose_ip($ip)) {
                return false;
            }
        } else {
            // Hostname: resolve all A/AAAA records and re-apply the private/reserved check
            // to prevent DNS rebinding attacks where a public domain resolves to an internal IP.
            $resolvedips = $this->resolve_host_ips($host);
            if (empty($resolvedips)) {
                // Fail closed: a host that does not resolve to any A/AAAA record must never be
                // treated as safe. Without this, a non-canonical IP-literal string that
                // filter_var() rejects but curl's own resolver still accepts as an address (e.g.
                // '127.000.000.1', rejected here for its leading zeros yet connected to
                // 127.0.0.1 by curl) falls through both loops below and reaches the 'return
                // true' at the end of this method untested.
                return false;
            }
            foreach ($resolvedips as $resolvedip) {
                if (!$this->is_public_ip($resolvedip)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Resolves a host name to every A and AAAA address it currently has.
     *
     * @param string $host The host name.
     * @return string[] Addresses; empty when the name does not resolve.
     */
    protected function resolve_host_ips(string $host): array {
        $ips = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = dns_get_record($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (!empty($record[$field])) {
                    $ips[] = $record[$field];
                }
            }
        }

        return $ips;
    }

    /**
     * Tells whether an address is on the public internet.
     *
     * @param string $ip A valid IPv4 or IPv6 address.
     * @return bool False for private, reserved and special-purpose addresses.
     */
    private function is_public_ip(string $ip): bool {
        $ispublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        return $ispublic !== false && !$this->is_special_purpose_ip($ip);
    }

    /**
     * Tells whether an IP address belongs to a range that is not the public internet but that
     * FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE does not always cover, depending on
     * the PHP version: carrier-grade NAT, benchmarking and documentation networks, the deprecated
     * site-local IPv6 range, and IPv6 addresses that embed an IPv4 one (IPv4-compatible ::/96,
     * IPv4-mapped, NAT64 and 6to4). PHP lets ::7f00:1 (::127.0.0.1) and ::a9fe:a9fe
     * (::169.254.169.254) through, and a host whose AAAA record answers one of them would otherwise
     * be pinned and contacted at the internal address.
     *
     * @param string $ip A valid IPv4 or IPv6 address.
     * @return bool True when the address is in one of those ranges.
     */
    private function is_special_purpose_ip(string $ip): bool {
        $ranges = [
            '100.64.0.0/10',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '::/96',
            '::ffff:0:0/96',
            '64:ff9b::/96',
            '2002::/16',
            'fec0::/10',
        ];

        return address_in_subnet($ip, implode(',', $ranges));
    }
}
