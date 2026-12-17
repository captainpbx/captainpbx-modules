<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

/**
 * When an agent gives the call to a person, and what the caller hears on the way. The fixed lines are
 * recorded beforehand (AgentLines), so they play when the AI service does not work.
 */
final class AgentHandoff
{
    /** Lines recorded as audio. The agent itself speaks "back" and "resume". */
    public const RECORDED = ['wait', 'hold', 'sorry', 'bye'];

    private const TEXT = [
        'en' => [
            'wait' => 'One moment, please.',
            'hold' => 'Please hold while I connect you.',
            'sorry' => 'Sorry, nobody is free right now.',
            'bye' => 'Sorry, nobody can take your call right now. Please try again later. Goodbye.',
            'back' => 'Sorry, nobody is free right now. Can I take a message, or help you another way?',
            'resume' => 'Sorry, I lost you for a moment. Please go on.',
        ],
        'es' => [
            'wait' => 'Un momento, por favor.',
            'hold' => 'Por favor, espere mientras le comunico.',
            'sorry' => 'Lo siento, no hay nadie disponible en este momento.',
            'bye' => 'Lo siento, nadie puede atender su llamada en este momento. Por favor, inténtelo más tarde. Adiós.',
            'back' => 'Lo siento, no hay nadie disponible en este momento. ¿Quiere dejar un mensaje o le ayudo de otra forma?',
            'resume' => 'Perdone, se ha cortado un momento. Continúe, por favor.',
        ],
        'de' => [
            'wait' => 'Einen Moment, bitte.',
            'hold' => 'Bitte warten Sie, ich verbinde Sie.',
            'sorry' => 'Leider ist gerade niemand frei.',
            'bye' => 'Leider kann gerade niemand Ihren Anruf annehmen. Bitte versuchen Sie es später noch einmal. Auf Wiederhören.',
            'back' => 'Leider ist gerade niemand frei. Möchten Sie eine Nachricht hinterlassen, oder kann ich anders helfen?',
            'resume' => 'Entschuldigung, die Verbindung war kurz weg. Bitte sprechen Sie weiter.',
        ],
        'fr' => [
            'wait' => 'Un instant, s’il vous plaît.',
            'hold' => 'Veuillez patienter, je vous mets en relation.',
            'sorry' => 'Désolé, personne n’est disponible pour le moment.',
            'bye' => 'Désolé, personne ne peut prendre votre appel pour le moment. Veuillez rappeler plus tard. Au revoir.',
            'back' => 'Désolé, personne n’est disponible pour le moment. Voulez-vous laisser un message, ou puis-je vous aider autrement ?',
            'resume' => 'Pardon, la ligne a coupé un instant. Je vous écoute.',
        ],
        'it' => [
            'wait' => 'Un momento, per favore.',
            'hold' => 'Attenda in linea, la metto in contatto.',
            'sorry' => 'Mi dispiace, al momento non c’è nessuno disponibile.',
            'bye' => 'Mi dispiace, al momento nessuno può rispondere. La preghiamo di richiamare più tardi. Arrivederci.',
            'back' => 'Mi dispiace, al momento non c’è nessuno disponibile. Vuole lasciare un messaggio, o posso aiutarla in altro modo?',
            'resume' => 'Mi scusi, la linea è caduta per un attimo. Continui pure.',
        ],
        'pt' => [
            'wait' => 'Um momento, por favor.',
            'hold' => 'Aguarde, por favor, vou transferir a sua ligação.',
            'sorry' => 'Desculpe, ninguém está disponível agora.',
            'bye' => 'Desculpe, ninguém pode atender a sua ligação agora. Por favor, tente mais tarde. Até logo.',
            'back' => 'Desculpe, ninguém está disponível agora. Quer deixar uma mensagem, ou posso ajudar de outra forma?',
            'resume' => 'Desculpe, a ligação falhou por um instante. Pode continuar.',
        ],
        'nl' => [
            'wait' => 'Een moment, alstublieft.',
            'hold' => 'Blijf aan de lijn, ik verbind u door.',
            'sorry' => 'Helaas is er op dit moment niemand vrij.',
            'bye' => 'Helaas kan niemand uw oproep nu aannemen. Probeer het later nog eens. Tot ziens.',
            'back' => 'Helaas is er op dit moment niemand vrij. Wilt u een bericht achterlaten, of kan ik u op een andere manier helpen?',
            'resume' => 'Excuses, de verbinding viel even weg. Gaat u verder.',
        ],
        'ja' => [
            'wait' => '少々お待ちください。',
            'hold' => 'おつなぎしますので、そのままお待ちください。',
            'sorry' => '申し訳ございません。ただいま対応できる者がおりません。',
            'bye' => '申し訳ございません。ただいまお電話に出られる者がおりません。後ほどおかけ直しください。失礼いたします。',
            'back' => '申し訳ございません。ただいま対応できる者がおりません。ご伝言を承りましょうか。それとも、ほかにお手伝いできることはございますか。',
            'resume' => '失礼いたしました。一瞬、音声が途切れました。どうぞお続けください。',
        ],
        'zh' => [
            'wait' => '请稍等。',
            'hold' => '请不要挂机，正在为您转接。',
            'sorry' => '抱歉，现在没有人能接听。',
            'bye' => '抱歉，现在没有人能接听您的电话，请稍后再拨。再见。',
            'back' => '抱歉，现在没有人能接听。您想留言，还是需要其他帮助？',
            'resume' => '抱歉，刚才线路中断了一下，请继续。',
        ],
    ];

    /**
     * Full, valid settings.
     *
     * @return array{unanswered: string, max_wait: int, slow_answers: int, lines: array<string, string>} lines holds only the organization's own texts
     */
    public static function clean(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $num = static fn (string $k, int $min, int $max, int $default): int => max($min, min($max, is_numeric($in[$k] ?? null) ? (int) $in[$k] : $default));
        $lines = [];
        foreach (array_keys(self::TEXT['en']) as $k) {
            $v = $in['lines'][$k] ?? '';
            $lines[$k] = mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '') ?? ''), 0, 300);
        }

        return [
            'unanswered' => ($in['unanswered'] ?? '') === 'fallback' ? 'fallback' : 'agent',
            'max_wait' => $num('max_wait', 4, 20, 8),
            'slow_answers' => $num('slow_answers', 0, 10, 3),
            'lines' => $lines,
        ];
    }

    /**
     * @param array<string, mixed> $agent row
     * @return array{unanswered: string, max_wait: int, slow_answers: int, lines: array<string, string>}
     */
    public static function of(array $agent): array
    {
        return self::clean(json_decode((string) ($agent['handoff'] ?? ''), true));
    }

    /** @return array<string, string> our words in a two-letter language, English when we have none */
    public static function standard(string $lang): array
    {
        return self::TEXT[$lang] ?? self::TEXT['en'];
    }

    /** What is said: the organization's own text, else ours in the agent's language. @param array<string, mixed> $agent row */
    public static function text(array $agent, string $line): string
    {
        $own = self::of($agent)['lines'][$line] ?? '';
        $lang = strtolower(explode('-', (string) ($agent['language'] ?? 'en'))[0]);

        return $own !== '' ? $own : self::standard($lang)[$line];
    }
}
