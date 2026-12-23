<?php

namespace Tests\Feature;

use App\Support\SentryFiltre;
use Illuminate\Database\QueryException;
use PDOException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Tests\TestCase;

/** Les alertes envoyées à Sentry disent la panne, jamais les données des clients. */
class SentryFiltreTest extends TestCase
{
    public function test_no_client_data_leaves_with_an_error(): void
    {
        $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'moussa@exemple.sn' for key 'clients_email_unique'");
        $e = new QueryException('mysql', 'insert into `clients` (`nom`, `telephone`, `email`) values (?, ?, ?)', ['Moussa Diop', '+221 77 123 45 67', 'moussa@exemple.sn'], $pdo);

        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($e), new ExceptionDataBag($pdo)]);
        $event->setRequest([
            'url' => 'https://api.hironda.com/api/suivi/Ab12Cd34Ef56Gh78Ij90Kl12Mn34?signature=9f8e7d6c5b4a39281706f5e4d3c2b1a0',
            'method' => 'POST',
            'query_string' => 'recherche=Moussa&page=2',
            'data' => ['passeport' => 'A1234567'],
            'cookies' => ['hironda_session' => 'secret'],
            'headers' => ['Authorization' => 'Bearer 1|secret', 'Cookie' => 'x', 'User-Agent' => 'Chrome'],
        ]);
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'Rappel envoyé au 77 123 45 67 (moussa@exemple.sn)'),
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, ['url' => 'https://api.hironda.com/api/clients?recherche=Diop']),
        ]);

        $sortie = SentryFiltre::avantEnvoi($event, EventHint::fromArray(['exception' => $e]));
        $tout = json_encode([
            array_map(fn ($b) => $b->getValue(), $sortie->getExceptions()),
            $sortie->getRequest(),
            array_map(fn ($b) => [$b->getMessage(), $b->getMetadata()], $sortie->getBreadcrumbs()),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach (['moussa@exemple.sn', 'Moussa', 'Diop', '77 123 45 67', 'A1234567', 'Bearer', 'secret', 'Ab12Cd34Ef56', '9f8e7d6c'] as $donnee) {
            $this->assertStringNotContainsString($donnee, $tout, "« {$donnee} » ne doit pas partir chez Sentry");
        }

        // La panne reste lisible : la requête sans ses valeurs, l'adresse, l'agent
        $this->assertStringContainsString('insert into `clients` (`nom`, `telephone`, `email`) values (?, ?, ?)', $sortie->getExceptions()[0]->getValue());
        $this->assertStringContainsString('Duplicate entry', $sortie->getExceptions()[1]->getValue());
        $this->assertSame('https://api.hironda.com/api/suivi/[jeton]?signature=…', $sortie->getRequest()['url']);
        $this->assertSame('recherche=…&page=…', $sortie->getRequest()['query_string']);
        $this->assertSame(['User-Agent' => 'Chrome'], $sortie->getRequest()['headers']);
        $this->assertArrayHasKey('reference', $sortie->getTags());
    }

    public function test_table_and_class_names_stay_readable(): void
    {
        $sql = 'select * from `inscription_prestations_options` where `id` = ? limit 1';
        $this->assertSame($sql, SentryFiltre::masquer($sql));
        $this->assertSame('App\Http\Controllers\API\ProductionController', SentryFiltre::masquer('App\Http\Controllers\API\ProductionController'));
    }
}
