<?php

namespace Tests\Unit;

use App\Support\MontantEnLettres;
use PHPUnit\Framework\TestCase;

/** « Arrêtée la présente facture à la somme de … » : orthographe traditionnelle. */
class MontantEnLettresTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function amounts_are_written_in_french_words(): void
    {
        $attendus = [
            0 => 'zéro', 1 => 'un', 16 => 'seize', 17 => 'dix-sept', 21 => 'vingt et un', 71 => 'soixante et onze',
            80 => 'quatre-vingts', 81 => 'quatre-vingt-un', 91 => 'quatre-vingt-onze', 99 => 'quatre-vingt-dix-neuf',
            100 => 'cent', 200 => 'deux cents', 201 => 'deux cent un', 1000 => 'mille', 1001 => 'mille un',
            80000 => 'quatre-vingt mille', 200000 => 'deux cent mille', 489000 => 'quatre cent quatre-vingt-neuf mille',
            1467000 => 'un million quatre cent soixante-sept mille', 2000000 => 'deux millions',
            80000000 => 'quatre-vingts millions', 200000000 => 'deux cents millions',
            1234567890 => 'un milliard deux cent trente-quatre millions cinq cent soixante-sept mille huit cent quatre-vingt-dix',
        ];
        foreach ($attendus as $n => $texte) {
            $this->assertSame($texte, MontantEnLettres::nombre($n), (string) $n);
        }
        $this->assertSame('un million quatre cent soixante-sept mille francs CFA', MontantEnLettres::somme(1467000.0, 'XOF'));
        $this->assertSame('cent euros', MontantEnLettres::somme(100.4, 'EUR'));
    }
}
