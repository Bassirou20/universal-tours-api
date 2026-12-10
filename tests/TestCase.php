<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Isolation transactionnelle pour TOUS les tests.
     *
     * Pourquoi pas RefreshDatabase ? Les migrations du projet sont spécifiques à
     * MySQL (ENUM, lockForUpdate, etc.) : on garde donc la BD live MySQL plutôt
     * qu'un SQLite mémoire. Mais chaque test s'exécute désormais dans une
     * transaction annulée à la fin :
     *   - plus de nettoyage manuel fragile en tearDown (les écritures du test
     *     disparaissent automatiquement, même si le test échoue à mi-parcours) ;
     *   - la BD partagée (dev) n'est plus polluée par des lignes de test
     *     orphelines ;
     *   - aucune écriture « commitée » → moins de charge sur MySQL (cause de la
     *     coupure de connexion observée en pleine suite).
     *
     * Compatibilité : les DB::transaction() applicatifs deviennent de simples
     * SAVEPOINT imbriqués — les tests de rollback (ex. 422 sur solde insuffisant)
     * restent donc valides. Les données SEEDÉES (committées avant le test, ex.
     * agences 1/2 des tests d'isolation) restent visibles puisque seul ce que le
     * test écrit est annulé.
     */
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Ce qui part « après la réponse » s'exécute tout de suite pendant les tests
        $this->withoutDefer();
    }
}
