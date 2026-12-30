<?php

namespace FriendsOfRedaxo\JsonLdManager;

/**
 * Prüfung der Legacy-Meta-Daten, die unverändert in den <head> der Website geschrieben werden.
 */
class LegacyMeta
{
    /** Enthält der Text nur statisches HTML und keinen Code? */
    public static function isAllowed(string $html): bool
    {
        if (preg_match('/<\s*(?:\?|script|iframe|object|embed|applet)|(?:javascript|vbscript):/i', $html)) {
            return false;
        }

        // Im Text eines korrekten Meta-Tags darf z. B. "once = ..." stehen, sonst ist es ein Event-Handler.
        $attribute = '\s+(?!on)[a-z][a-z0-9:_-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?';
        $rest = (string) preg_replace('~<meta(?:' . $attribute . ')*\s*/?>~i', '', $html);

        return !preg_match('~[\s<"\'/]on[a-z]+\s*=~i', $rest);
    }
}
