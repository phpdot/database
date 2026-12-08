<?php

declare(strict_types=1);

/**
 * MigrationCreator turns the typed name into snake case, and refuses one that cannot be a migration name or is taken.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Migration;

use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationCreator;
use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Tests\Support\MigrationTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MigrationCreatorTest extends TestCase
{
    private MigrationTree $tree;

    protected function setUp(): void
    {
        $this->tree = new MigrationTree();
    }

    protected function tearDown(): void
    {
        $this->tree->remove();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function typedNames(): array
    {
        return [
            'snake case' => ['create_users_table', 'create_users_table'],
            'studly case' => ['CreateUsersTable', 'create_users_table'],
            'camel case' => ['createUsersTable', 'create_users_table'],
            'words' => ['create users table', 'create_users_table'],
            'dashes' => ['create-users-table', 'create_users_table'],
            'mixed separators' => ['  Create  users-Table ', 'create_users_table'],
            'an acronym' => ['AddHTMLBodyToMails', 'add_html_body_to_mails'],
            'digits inside' => ['AddOauth2Clients', 'add_oauth2_clients'],
            'upper case' => ['CREATE_USERS', 'create_users'],
        ];
    }

    #[Test]
    #[DataProvider('typedNames')]
    public function theTypedNameBecomesSnakeCase(string $typed, string $name): void
    {
        $path = new MigrationCreator()->create($typed, $this->tree->root);

        self::assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_' . $name . '\.php$/', basename($path));
        self::assertSame([basename($path, '.php') => $path], new MigrationFiles()->under($this->tree->root));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function impossibleNames(): array
    {
        return [
            'empty' => [''],
            'only spaces' => ['   '],
            'only separators' => ['--'],
            'starting with a digit' => ['2fa_codes'],
            'a dot' => ['create.users'],
            'a slash' => ['../create_users'],
            'a letter outside ascii' => ['créer_utilisateurs'],
            'punctuation' => ['create_users!'],
        ];
    }

    #[Test]
    #[DataProvider('impossibleNames')]
    public function aNameThatCannotBecomeAMigrationNameIsRefused(string $typed): void
    {
        try {
            new MigrationCreator()->create($typed, $this->tree->root);
            self::fail('The name must be refused.');
        } catch (MigrationException $refusal) {
            self::assertStringContainsString('cannot be a migration name', $refusal->getMessage());
        }

        self::assertSame([], new MigrationFiles()->under($this->tree->root));
    }

    #[Test]
    public function aNameAlreadyAmongTheMigrationsIsRefusedWhateverItsDateOrFolder(): void
    {
        $this->tree->put('2026/11/2026_11_12_000001_create_users_table.php');

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage("A migration named 'create_users_table' already exists: 2026_11_12_000001_create_users_table.");

        new MigrationCreator()->create('CreateUsersTable', $this->tree->root);
    }

    #[Test]
    public function aNameThatOnlyEndsLikeAnotherIsNotTaken(): void
    {
        $this->tree->put('2026_11_12_000001_create_users_table.php');

        $path = new MigrationCreator()->create('users_table', $this->tree->root);

        self::assertStringEndsWith('_users_table.php', $path);
        self::assertCount(2, new MigrationFiles()->under($this->tree->root));
    }

    #[Test]
    public function theDirectoryIsCreatedWhenItDoesNotExist(): void
    {
        $path = new MigrationCreator()->create('create_users_table', "{$this->tree->root}/database/migrations", 'users', true);

        self::assertFileExists($path);
        self::assertStringContainsString("'users'", (string) file_get_contents($path));
    }
}
