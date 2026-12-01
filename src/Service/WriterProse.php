<?php

declare(strict_types=1);

namespace App\Service;

final class WriterProse
{
    private const GREETING = '/^\h*[>"„“*]*\h*(?:Guten (?:Tag|Morgen|Abend)|Grüß Gott|Grüezi|Servus|Moin|Sehr geehrte[rsn]?|Hallo|Liebe[rs]?|Dear|Hello|Hi|Hey|Good (?:morning|afternoon|evening)|Greetings|To whom it may concern|Bonjour|Bonsoir|Hola|Buongiorno|Geachte|Hej)\b/iu';
    private const SIGN_OFF = '(?:with )?(?:kind|best|warm(?:est)?) regards|(?:best|warm(?:est)?) wishes'
        .'|(?:thanks|thank you) and regards|(?:vielen )?Dank und Gru(?:ß|ss)'
        .'|(?:mit (?:freundlichen|besten|herzlichen|lieben)|viele|beste|liebe|herzliche|freundliche|sportliche|kollegiale) Grü(?:ß|ss)e[n]?'
        .'|mit freundlichem Gru(?:ß|ss)|(?:yours )?(?:sincerely|faithfully|cordially)'
        .'|Happy Holidays|Guten Rutsch|Frohe Weihnachten|Schöne Feiertage|Merry Christmas|Happy New Year|Hochachtungsvoll|All the best|Take care|Cordialement|Saludos';
    private const WORDS = [
        'de' => 'ich|wir|Ihre[rsnm]?|Ihnen|Sie|der|die|das|den|dem|ein(?:e[rsnm]?)?|und|ist|sind|für|auf|mit|aus|von|bei|nach|zum|zur|dass|wenn|kann|wird|habe|bitte|Dank|danke|betrifft|Rückfragen|Rückmeldung|Meldung|Befund|Prüfung|Verfügung|herzlichen|vielen|gerne|jederzeit|erreichbar',
        'en' => 'I|we|you|your|the|this|these|those|that|and|is|are|with|would|could|should|to|of|for|from|have|has|can|will|when|about|by|please|thanks?|affects?|findings?|response|questions?|looking|hearing|soon|welcome|gladly|available',
        'fr' => 'je|vous|nous|votre|dans|pour|avec|les|une|est|sont|sur|merci|veuillez|signalement|reste|disponible|besoin|questions?',
        'nl' => 'ik|wij|jullie|uw|deze|een|voor|het|zijn|door|met|naar|bij|heeft|van|niet|bedankt|graag|blijf|blijven|beschikbaar|vragen|welkom',
        'es' => 'usted|ustedes|esta|esto|para|una|los|las|del|desde|sobre|puede|también|gracias|quiero|informarles',
        'it' => 'voi|vostra|sono|della|nella|quella|sulla|potete|anche|abbiamo|grazie|vorrei|segnalazione',
        'pt' => 'vocês?|nossa|pela|pelo|essa|isso|pode|também|são|não|uma|com|obrigad[oa]',
        'sv' => 'för|och|att|från|detta|denna|finns|också|skulle|tack|gärna|jag|ni|tillgänglig|frågor|välkomna|välkommen',
        'da' => 'jeres|også|ikke|denne|dette|findes|ville|eller|med|til|tak|venligst',
        'fi' => 'olen|teidän|tämä|tässä|meidän|että|kanssa|myös|siitä|kiitos',
    ];

    public static function startsWithGreeting(string $text): bool
    {
        return preg_match(self::GREETING, ltrim($text)) === 1;
    }

    public static function problem(array $draft, string $language, bool $allowLeadingGreeting): ?string
    {
        foreach (['opening', 'closing'] as $field) {
            $sentences = preg_split('/\R+|(?<=[.!?;])\h+|(?<=[.!?]["“”»’)])\h+|(?<=[。！？])/u', trim($draft[$field]));
            foreach ($sentences as $index => $sentence) {
                if (self::startsWithGreeting($sentence)) {
                    if (!$allowLeadingGreeting || $field !== 'opening' || $index !== 0) return 'writer_salutation';
                    // With no fixed greeting, allow the single leading greeting requested by the built-in profile.
                    $local = $language === 'de' ? 'Guten (?:Tag|Morgen|Abend)|Sehr geehrte[rsn]?|Hallo' : 'Dear|Hello|Hi|Good (?:morning|afternoon|evening)';
                    if (!preg_match('/^\h*(?:'.$local.')\b/iu', $sentence)) return 'writer_salutation';
                    $sentence = explode(',', $sentence, 2)[1] ?? '';
                    if (self::startsWithGreeting($sentence)) return 'writer_salutation';
                }
                if (self::signOff($sentence)) return 'writer_sign_off';
                if (self::foreign($sentence, $language)) return 'writer_language';
            }
        }
        return null;
    }

    private static function signOff(string $sentence): bool
    {
        $sentence = preg_replace('/\h+/u', ' ', $sentence);
        $formula = '(?:'.self::SIGN_OFF.'|regards|cheers|(?:[\p{L}-]+e\h+)?Grü(?:ß|ss)e|Gru(?:ß|ss))';
        return preg_match('/^\h*'.$formula.'(?=\h*,|\h*[.!?]?\h*$)/iu', $sentence) === 1
            || preg_match('/(?:,|\h[-–—])\h*'.$formula.'\h*[,!.?]?\h*$/iuD', $sentence) === 1
            || preg_match('/\b(?:'.self::SIGN_OFF.')\h*[,!.?]?\h*$/iuD', $sentence) === 1;
    }

    private static function foreign(string $sentence, string $language): bool
    {
        // The approved page and parameter may contain words from either language.
        $sentence = preg_replace('/(?<=\S\h)["„“][^"“”]*["“”]/u', ' ', $sentence);
        if (preg_match('/[\p{Cyrillic}\p{Greek}\p{Arabic}\p{Hebrew}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Devanagari}]/u', $sentence)) return true;
        if (preg_match('/^\h*(?:merci|gracias|grazie|bedankt|obrigad[oa]|kiitos|vielen Dank|danke|thank you|thanks)\b/iu', $sentence, $match)) {
            $expected = $language === 'de' ? '/^(?:vielen Dank|danke)$/i' : '/^(?:thank you|thanks)$/i';
            if (!preg_match($expected, ltrim($match[0]))) return true;
        }
        $words = preg_match_all('/\p{L}+/u', $sentence);
        $expected = preg_match_all('/\b(?:'.self::WORDS[$language].')\b/iu', $sentence);
        foreach (self::WORDS as $code => $markers) {
            if ($code === $language) continue;
            $count = preg_match_all('/\b(?:'.$markers.')\b/iu', $sentence);
            // Short phrases need a higher proportion of markers than full sentences.
            if ($count > $expected && $count >= 2 && $count >= $words / ($words <= 5 ? 2 : 5)) return true;
        }
        return false;
    }
}
