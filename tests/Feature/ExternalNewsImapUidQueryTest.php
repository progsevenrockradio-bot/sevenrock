<?php
namespace Tests\Feature;

use App\Services\ExternalNewsIntakeService;
use Tests\TestCase;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Query\WhereQuery;

class ExternalNewsImapUidQueryTest extends TestCase
{
    private function query(): WhereQuery
    {
        $client = app(ClientManager::class)->make(['host'=>'imap.example.test','username'=>'fixture','password'=>'unused']);
        return new WhereQuery($client);
    }

    private function applyFilter(WhereQuery $query, int $lastUid): WhereQuery
    {
        $service = (new \ReflectionClass(ExternalNewsIntakeService::class))->newInstanceWithoutConstructor();
        return (new \ReflectionMethod($service, 'applyIncrementalUidFilter'))->invoke($service, $query, $lastUid);
    }

    public function test_actual_webklex_serializes_incremental_uid_as_unquoted_sequence_set(): void
    {
        $query = $this->query()->since('2026-12-04');
        $raw = $this->applyFilter($query, 43539)->generate_query();
        $this->assertStringContainsString('SINCE', $raw);
        $this->assertStringContainsString('UID 43540:*', $raw);
        $this->assertStringNotContainsString('UID "', $raw);
    }

    public function test_first_round_has_no_uid_filter_and_keeps_date_cutoff(): void
    {
        $query = $this->query()->since('2026-12-04');
        $before = $query->generate_query();
        $this->assertSame($query, $this->applyFilter($query, 0));
        $this->assertSame($before, $query->generate_query());
        $this->assertStringNotContainsString('UID', $query->generate_query());
    }
}
