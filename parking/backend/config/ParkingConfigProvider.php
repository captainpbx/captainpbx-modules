<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\Modules\Parking\Service\ParkingService;

/** Generates res_parking_captain.conf (tryinclude - never writes /etc/asterisk). */
final class ParkingConfigProvider implements ConfigProvider
{
    public function __construct(
        private readonly ParkingService $service,
        private readonly MohClassLookup $moh,
    ) {
    }

    public function fragments(): array
    {
        $body = "; CaptainPBX generated parking lots — do not edit\n\n";
        $body .= $this->placeholderDefaultLot();
        $any = false;
        foreach ($this->service->compileSets() as $set) {
            $slug = $set['tenant_slug'];
            $ctx = $set['context'];
            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $spaces = $row['spaces'] ?? [];
                if ($spaces === []) {
                    continue;
                }
                $any = true;
                $lot = EndpointName::parkingLot($slug, (string) $row['id']);
                $first = (int) $spaces[0]['asterisk_space'];
                $last = (int) $spaces[count($spaces) - 1]['asterisk_space'];
                $moh = 'default';
                if (!empty($row['moh_class_id']) && is_string($row['moh_class_id'])) {
                    $moh = $this->moh->asteriskClassName($ctx, $row['moh_class_id']) ?? 'default';
                }
                $find = (string) ($row['find_slot'] ?? 'first') === 'next' ? 'next' : 'first';
                $body .= '[' . $lot . "]\n";
                $body .= 'parkpos => ' . $first . '-' . $last . "\n";
                $body .= 'context => ' . EndpointName::parking($slug) . "\n";
                $body .= 'parkingtime => ' . max(15, (int) ($row['parking_time'] ?? 90)) . "\n";
                $body .= "comebacktoorigin => no\n";
                $body .= 'comebackcontext => ' . EndpointName::parkingTimeout($slug) . "\n";
                $body .= 'comebackdialtime => ' . max(5, (int) ($row['comeback_dial_time'] ?? 20)) . "\n";
                $body .= 'findslot => ' . $find . "\n";
                $body .= 'parkedmusicclass => ' . $this->safeMoh($moh) . "\n";
                $body .= "parkedplay => no\n";
                $body .= "parkinghints => yes\n\n";
            }
        }
        if (!$any) {
            $body .= "; (no parking lots)\n";
        }

        return [new ConfigFragment('res_parking_captain.conf', $body, 'parking')];
    }

    /**
     * Named [default] first so Asterisk does not invent parkext 700 / 701-750.
     * Unused parkpos range; tenant lots follow with parkinghints enabled.
     */
    private function placeholderDefaultLot(): string
    {
        return "[default]\n"
            . "parkpos => 39990-39991\n"
            . "context => captain-parking-unused\n"
            . "comebacktoorigin => no\n"
            . "parkinghints => no\n\n";
    }

    private function safeMoh(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]/', '', $value) ?: 'default';
    }
}
