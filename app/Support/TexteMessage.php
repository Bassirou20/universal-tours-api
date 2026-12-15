<?php

namespace App\Support;

/**
 * Texte écrit dans la fenêtre « Envoyer un message » (même convention que WhatsApp :
 * *gras*, _italique_, une ligne vide entre deux paragraphes), mis en forme pour un e-mail.
 */
class TexteMessage
{
    public static function enHtml(string $texte): string
    {
        $paragraphes = preg_split("/\n[ \t]*\n/", trim(str_replace("\r", '', $texte))) ?: [];

        return collect($paragraphes)
            ->map(fn ($p) => trim($p))
            ->filter(fn ($p) => $p !== '')
            ->map(function (string $p) {
                $h = e($p);
                $h = preg_replace('/(?<![\w*])\*([^*\n]+?)\*(?![\w*])/u', '<strong>$1</strong>', $h);
                $h = preg_replace('/(?<![\w_])_([^_\n]+?)_(?![\w_])/u', '<em>$1</em>', $h);
                // Pas de retrait : le contenu passe ensuite par Markdown
                return '<p>' . implode("<br>\n", array_map('trim', explode("\n", $h))) . '</p>';
            })
            ->implode("\n\n");
    }

    public static function enTexte(string $texte): string
    {
        $t = trim(str_replace("\r", '', $texte));
        $t = preg_replace('/(?<![\w*])\*([^*\n]+?)\*(?![\w*])/u', '$1', $t);

        return preg_replace('/(?<![\w_])_([^_\n]+?)_(?![\w_])/u', '$1', $t);
    }
}
