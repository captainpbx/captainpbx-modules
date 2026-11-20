<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

/**
 * Starting points only. Picking one fills an editable draft; nothing is saved until the admin saves,
 * and every field (name, number, wording, who is alerted, priority) can be changed. Meanings differ
 * between hospitals and regions.
 */
final class TemplateCatalog
{
    /** @return list<array{key: string, label: string, note: string, codes: list<array<string, mixed>>}> */
    public function sets(): array
    {
        $c = static fn (string $name, string $short, string $desc, string $cat, string $color, string $prio, string $num, string $loc, string $msg, string $dup = 'new'): array => [
            'name' => $name,
            'short_name' => $short,
            'description' => $desc,
            'category' => $cat,
            'color' => $color,
            'priority' => $prio,
            'dial_number' => $num,
            'ask_location' => $loc,
            'ask_confirm' => $prio !== 'emergency',
            'duplicate_policy' => $dup,
            'message_text' => $msg,
            'repeat_count' => $prio === 'information' ? 1 : 3,
            'repeat_interval' => 5,
        ];
        $req = 'required';

        return [
            [
                'key' => 'us_plain',
                'label' => 'Hospital – US plain language',
                'note' => 'Plain words instead of colors, as many US hospital associations now recommend.',
                'codes' => [
                    $c('Medical emergency – adult', 'MED ADULT', 'Adult cardiac or respiratory arrest.', 'Medical', 'blue', 'emergency', '5551', $req, 'Medical emergency, adult, {location}. Medical emergency, adult, {location}. Resuscitation team respond.'),
                    $c('Medical emergency – child', 'MED CHILD', 'Pediatric cardiac or respiratory arrest.', 'Medical', 'blue', 'emergency', '5552', $req, 'Medical emergency, child, {location}. Pediatric resuscitation team respond.'),
                    $c('Rapid response', 'RAPID', 'Patient getting worse; early help needed.', 'Medical', 'yellow', 'urgent', '5553', $req, 'Rapid response, {location}. Rapid response team respond.'),
                    $c('Stroke alert', 'STROKE', 'Suspected stroke.', 'Medical', 'purple', 'emergency', '5554', $req, 'Stroke alert, {location}. Stroke team respond.'),
                    $c('Fire', 'FIRE', 'Fire or smoke.', 'Facility', 'red', 'emergency', '5560', $req, 'Facility alert. Fire, {location}. Follow the fire plan.', 'join_rebroadcast'),
                    $c('Security – combative person', 'SECURITY', 'Violent or aggressive person.', 'Security', 'gray', 'emergency', '5561', $req, 'Security alert. Combative person, {location}. Security respond.'),
                    $c('Active threat', 'THREAT', 'Person with a weapon or active shooter.', 'Security', 'silver', 'emergency', '5562', 'optional', 'Security alert. Active threat, {location}. Run, hide, or secure in place.', 'join_rebroadcast'),
                    $c('Missing infant or child', 'MISSING CHILD', 'Infant or child abduction or missing child.', 'Security', 'pink', 'emergency', '5563', 'optional', 'Security alert. Missing infant or child, last seen {location}. Watch all exits.', 'join_rebroadcast'),
                    $c('Hazardous spill', 'HAZMAT', 'Chemical or hazardous material spill.', 'Facility', 'orange', 'urgent', '5564', $req, 'Facility alert. Hazardous spill, {location}. Keep away from the area.'),
                    $c('Evacuation', 'EVACUATE', 'Evacuate an area or the building.', 'Facility', 'green', 'emergency', '5565', 'optional', 'Facility alert. Evacuation, {location}. Follow your evacuation plan.', 'join_rebroadcast'),
                    $c('Mass casualty', 'SURGE', 'External disaster; many patients expected.', 'External', 'orange', 'emergency', '5566', 'off', 'Mass casualty incident. Activate the surge plan. All available staff report to your area.', 'join_rebroadcast'),
                    $c('Severe weather', 'WEATHER', 'Severe weather warning.', 'External', 'yellow', 'information', '5567', 'off', 'Weather alert. Severe weather expected. Follow the weather plan.', 'join_notify'),
                ],
            ],
            [
                'key' => 'us_colors',
                'label' => 'Hospital – US color codes',
                'note' => 'Classic color names. Meanings vary between hospitals; check each one.',
                'codes' => [
                    $c('Code Blue', 'CODE BLUE', 'Cardiac or respiratory arrest.', 'Medical', 'blue', 'emergency', '5551', $req, 'Code Blue, {location}. Code Blue, {location}. Code Blue team respond immediately.'),
                    $c('Code Red', 'CODE RED', 'Fire or smoke.', 'Facility', 'red', 'emergency', '5552', $req, 'Code Red, {location}. Code Red, {location}.', 'join_rebroadcast'),
                    $c('Code Pink', 'CODE PINK', 'Infant or child abduction.', 'Security', 'pink', 'emergency', '5553', 'optional', 'Code Pink, {location}. Watch all exits.', 'join_rebroadcast'),
                    $c('Code Gray', 'CODE GRAY', 'Combative person.', 'Security', 'gray', 'emergency', '5554', $req, 'Code Gray, {location}. Security respond.'),
                    $c('Code Silver', 'CODE SILVER', 'Person with a weapon or active shooter.', 'Security', 'silver', 'emergency', '5555', 'optional', 'Code Silver, {location}. Run, hide, or secure in place.', 'join_rebroadcast'),
                    $c('Code White', 'CODE WHITE', 'Violence or security emergency.', 'Security', 'white', 'emergency', '5556', $req, 'Code White, {location}. Security respond.'),
                    $c('Code Orange', 'CODE ORANGE', 'Hazardous material incident.', 'Facility', 'orange', 'urgent', '5557', $req, 'Code Orange, {location}. Keep away from the area.'),
                    $c('Code Yellow', 'CODE YELLOW', 'Disaster or mass casualty.', 'External', 'yellow', 'emergency', '5558', 'off', 'Code Yellow. Activate the disaster plan. All available staff report to your area.', 'join_rebroadcast'),
                    $c('Code Black', 'CODE BLACK', 'Bomb threat.', 'Security', 'black', 'emergency', '5559', 'optional', 'Code Black, {location}. Follow the bomb threat plan.', 'join_rebroadcast'),
                    $c('Code Green', 'CODE GREEN', 'Evacuation.', 'Facility', 'green', 'emergency', '5560', 'optional', 'Code Green, {location}. Follow your evacuation plan.', 'join_rebroadcast'),
                ],
            ],
            [
                'key' => 'uk_nhs',
                'label' => 'Hospital – UK NHS',
                'note' => '2222 is the national crash call number in UK hospitals.',
                'codes' => [
                    $c('Adult cardiac arrest', '2222 ADULT', 'Adult crash call.', 'Medical', 'blue', 'emergency', '2222', $req, 'Adult cardiac arrest, {location}. Adult cardiac arrest, {location}.'),
                    $c('Paediatric emergency', '2222 PAEDS', 'Paediatric crash call.', 'Medical', 'blue', 'emergency', '2223', $req, 'Paediatric emergency, {location}. Paediatric team respond.'),
                    $c('Neonatal emergency', '2222 NEO', 'Neonatal crash call.', 'Medical', 'blue', 'emergency', '2224', $req, 'Neonatal emergency, {location}. Neonatal team respond.'),
                    $c('Obstetric emergency', '2222 OBS', 'Obstetric crash call.', 'Medical', 'purple', 'emergency', '2225', $req, 'Obstetric emergency, {location}. Obstetric team respond.'),
                    $c('Trauma call', 'TRAUMA', 'Major trauma.', 'Medical', 'red', 'emergency', '2226', $req, 'Trauma call, {location}. Trauma team respond.'),
                    $c('Fire', 'FIRE', 'Fire or smoke.', 'Facility', 'red', 'emergency', '2227', $req, 'Fire, {location}. Follow the fire plan.', 'join_rebroadcast'),
                    $c('Major incident', 'MAJOR INC', 'Declared major incident.', 'External', 'orange', 'emergency', '2228', 'off', 'Major incident declared. Activate the major incident plan.', 'join_rebroadcast'),
                ],
            ],
            [
                'key' => 'australia',
                'label' => 'Hospital – Australia',
                'note' => 'Colors as commonly used in Australian hospitals.',
                'codes' => [
                    $c('Code Blue', 'CODE BLUE', 'Medical emergency.', 'Medical', 'blue', 'emergency', '5551', $req, 'Code Blue, {location}. Code Blue, {location}.'),
                    $c('Code Red', 'CODE RED', 'Fire or smoke.', 'Facility', 'red', 'emergency', '5552', $req, 'Code Red, {location}.', 'join_rebroadcast'),
                    $c('Code Purple', 'CODE PURPLE', 'Bomb threat.', 'Security', 'purple', 'emergency', '5553', 'optional', 'Code Purple, {location}.', 'join_rebroadcast'),
                    $c('Code Black', 'CODE BLACK', 'Personal threat.', 'Security', 'black', 'emergency', '5554', $req, 'Code Black, {location}. Security respond.'),
                    $c('Code Yellow', 'CODE YELLOW', 'Internal emergency.', 'Facility', 'yellow', 'urgent', '5555', 'optional', 'Code Yellow, {location}.'),
                    $c('Code Brown', 'CODE BROWN', 'External emergency.', 'External', 'brown', 'emergency', '5556', 'off', 'Code Brown. External emergency. Activate the external plan.', 'join_rebroadcast'),
                    $c('Code Orange', 'CODE ORANGE', 'Evacuation.', 'Facility', 'orange', 'emergency', '5557', 'optional', 'Code Orange, {location}. Evacuate.', 'join_rebroadcast'),
                    $c('Code Grey', 'CODE GREY', 'Aggressive person, no weapon.', 'Security', 'gray', 'emergency', '5558', $req, 'Code Grey, {location}. Security respond.'),
                ],
            ],
            [
                'key' => 'canada',
                'label' => 'Hospital – Canada',
                'note' => 'Colors as commonly used in Canadian (Ontario) hospitals.',
                'codes' => [
                    $c('Code Blue', 'CODE BLUE', 'Cardiac arrest, adult.', 'Medical', 'blue', 'emergency', '5551', $req, 'Code Blue, {location}. Code Blue, {location}.'),
                    $c('Code Pink', 'CODE PINK', 'Cardiac arrest, child or infant.', 'Medical', 'pink', 'emergency', '5552', $req, 'Code Pink, {location}.'),
                    $c('Code Red', 'CODE RED', 'Fire.', 'Facility', 'red', 'emergency', '5553', $req, 'Code Red, {location}.', 'join_rebroadcast'),
                    $c('Code White', 'CODE WHITE', 'Violent or aggressive person.', 'Security', 'white', 'emergency', '5554', $req, 'Code White, {location}. Security respond.'),
                    $c('Code Amber', 'CODE AMBER', 'Missing or abducted child.', 'Security', 'amber', 'emergency', '5555', 'optional', 'Code Amber, last seen {location}. Watch all exits.', 'join_rebroadcast'),
                    $c('Code Silver', 'CODE SILVER', 'Person with a weapon.', 'Security', 'silver', 'emergency', '5556', 'optional', 'Code Silver, {location}.', 'join_rebroadcast'),
                    $c('Code Orange', 'CODE ORANGE', 'External disaster.', 'External', 'orange', 'emergency', '5557', 'off', 'Code Orange. External disaster. Activate the disaster plan.', 'join_rebroadcast'),
                    $c('Code Green', 'CODE GREEN', 'Evacuation.', 'Facility', 'green', 'emergency', '5558', 'optional', 'Code Green, {location}. Evacuate.', 'join_rebroadcast'),
                ],
            ],
            [
                'key' => 'clinic',
                'label' => 'Clinic or small site',
                'note' => 'A short set for clinics and small sites.',
                'codes' => [
                    $c('Medical emergency', 'MEDICAL', 'Someone needs urgent medical help.', 'Medical', 'blue', 'emergency', '5551', 'optional', 'Medical emergency, {location}. Clinical staff respond.'),
                    $c('Fire', 'FIRE', 'Fire or smoke.', 'Facility', 'red', 'emergency', '5552', 'optional', 'Fire, {location}. Leave the building by the nearest exit.', 'join_rebroadcast'),
                    $c('Security', 'SECURITY', 'Aggressive person or threat.', 'Security', 'gray', 'emergency', '5553', 'optional', 'Security alert, {location}. Staff, stay safe and call for help.'),
                    $c('Evacuation', 'EVACUATE', 'Leave the building.', 'Facility', 'green', 'emergency', '5554', 'off', 'Please leave the building now by the nearest exit.', 'join_rebroadcast'),
                ],
            ],
        ];
    }
}
