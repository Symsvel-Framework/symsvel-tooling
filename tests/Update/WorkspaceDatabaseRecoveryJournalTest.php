<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Tests\Update;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use SymSvel\Tooling\Update\WorkspaceDatabaseRecoveryJournal;

final class WorkspaceDatabaseRecoveryJournalTest extends TestCase
{
    private string $root;
    private string $directory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-db-evidence-'.bin2hex(random_bytes(8));
        $this->directory = $this->root.'/transactions/'.str_repeat('a', 32);
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testPersistentInFlightStateAndArchiveFingerprint(): void
    {
        $journal = new WorkspaceDatabaseRecoveryJournal($this->directory, str_repeat('b', 32), ['driver'=>'pdo_sqlite','path'=>'/db.sqlite']);
        self::assertSame('capturing', $this->state()['state']);
        $archive = $this->directory.'/.database-test';
        file_put_contents($archive, 'archive');
        $checkpoint = ['driver'=>'sqlite','path'=>$archive];
        $journal->captured($checkpoint);
        self::assertSame(hash_file('sha256', $archive), $this->state()['checkpoint']['sha256']);
        $journal->beforeRestore($checkpoint);
        self::assertSame('restoring', $this->state()['state']);
        self::assertSame(str_repeat('b', 32), $this->state()['transaction']);
        self::assertFileExists($archive);
        $journal->databaseRestored();
        self::assertSame('database_restored', $this->state()['state']);
        $journal->workspaceRestored();
        self::assertSame('workspace_restored', $this->state()['state']);
    }

    public function testAlteredArchiveIsNotAuthorizedForRestore(): void
    {
        $journal = new WorkspaceDatabaseRecoveryJournal($this->directory, str_repeat('b', 32), ['driver'=>'pdo_pgsql','dbname'=>'fixture']);
        $archive = $this->directory.'/.database-test';
        file_put_contents($archive, 'archive');
        $checkpoint = ['driver'=>'postgresql','path'=>$archive,'identity'=>['fixture','server','5432','1']];
        $journal->captured($checkpoint);
        file_put_contents($archive, 'changed');
        try {
            $journal->beforeRestore($checkpoint);
            self::fail('Altered archive authorized.');
        } catch (\RuntimeException) {
            self::assertSame('captured', $this->state()['state']);
            self::assertSame('changed', file_get_contents($archive));
        }
    }

    public function testCleanupRejectsEveryNonFinalStateAndMalformedEvidence(): void
    {
        $journal = new WorkspaceDatabaseRecoveryJournal($this->directory, str_repeat('b', 32), ['driver'=>'pdo_sqlite','path'=>'/db.sqlite']);
        $this->assertCleanupRefused();
        $archive = $this->directory.'/.database-test';
        file_put_contents($archive, 'archive');
        $checkpoint = ['driver'=>'sqlite','path'=>$archive];
        $journal->captured($checkpoint);
        $this->assertCleanupRefused();
        $journal->beforeRestore($checkpoint);
        $this->assertCleanupRefused();
        $journal->databaseRestored();
        $this->assertCleanupRefused();
        $journal->workspaceRestored();
        WorkspaceDatabaseRecoveryJournal::assertCleanupAllowed($this->directory);
        file_put_contents($this->directory.'/database-recovery.json', '{');
        $this->assertCleanupRefused();
    }

    private function assertCleanupRefused(): void
    {
        try {
            WorkspaceDatabaseRecoveryJournal::assertCleanupAllowed($this->directory);
            self::fail('Unresolved database evidence must not authorize cleanup.');
        } catch (\RuntimeException) {
            self::assertFileExists($this->directory.'/database-recovery.json');
        }
    }

    private function state(): array
    {
        return json_decode(file_get_contents($this->directory.'/database-recovery.json'), true, 16, JSON_THROW_ON_ERROR);
    }
}
