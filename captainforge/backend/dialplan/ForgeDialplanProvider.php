<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Dialplan;

use CaptainPbx\CaptainCore\Dialplan\CallStep;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItems;

/**
 * One small context for each script or dialplan piece. It runs the item, checks its answer and
 * hands it over. An answer is only passed on when nothing in it can change the dialplan.
 */
final class ForgeDialplanProvider implements DialplanProvider
{
    public const SERVICE = 'agi://127.0.0.1:4573/';

    /** Steps in one call, so two steps that lead to each other cannot run forever. */
    public const MAX_STEPS = 50;

    public function __construct(
        private readonly ForgeItems $items,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->items->all() as $item) {
            $run = $item['kind'] === 'agi' ? self::script($item['id']) : self::own($item['contents']);
            if ($run !== null) {
                $context = ForgeItems::context($item['id']);
                $out[] = new DialplanFragment($context, self::context($context, $run), 'captainforge');
            }
        }

        return $out;
    }

    /** The script service sets the state itself, because Asterisk reports success for a stopped script too. */
    private static function script(string $id): string
    {
        return ' same => n,AGI(' . self::SERVICE . strtolower($id) . ")\n";
    }

    private static function own(string $text): ?string
    {
        $entry = DialplanText::contexts($text)[0] ?? null;

        return $entry === null ? null : " same => n,Gosub({$entry},s,1)\n same => n,Set(" . CallStep::STATE . "=ok)\n";
    }

    private static function context(string $name, string $run): string
    {
        $result = CallStep::RESULT;
        $state = CallStep::STATE;

        return "[{$name}]\n"
            . "exten => run,1,Set({$state}=failed)\n"
            . " same => n,Set(CAPTAIN_STEP_BEFORE=\${{$result}})\n"
            . " same => n,Set({$result}=)\n"
            . " same => n,Set(RESULT=)\n"
            . " same => n,Set(CAPTAIN_STEP_COUNT=\$[0\${CAPTAIN_STEP_COUNT} + 1])\n"
            . ' same => n,GotoIf($[${CAPTAIN_STEP_COUNT} > ' . self::MAX_STEPS . "]?end)\n"
            . $run
            . " same => n,Set({$result}=\${FILTER(A-Za-z0-9_.+\\-,\${RESULT})})\n"
            . " same => n,ExecIf(\$[\${LEN(\${{$result}})} != \${LEN(\${RESULT})} | \${LEN(\${{$result}})} > 40]?Set({$result}=))\n"
            . " same => n(end),Return()\n";
    }
}
