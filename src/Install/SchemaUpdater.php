<?php

declare(strict_types=1);

namespace App\Install;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SchemaUpdater
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')] private readonly DependencyFactory $df,
    ) {}

    public function pending(): int
    {
        $this->df->getMetadataStorage()->ensureInitialized();

        return \count($this->df->getMigrationStatusCalculator()->getNewMigrations());
    }

    /**
     * @return int number of migrations applied
     *
     * @throws UnknownDatabase if the database does not belong to this program; nothing is changed then
     */
    public function run(): int
    {
        $this->df->getMetadataStorage()->ensureInitialized();
        if (\count($this->df->getMigrationStatusCalculator()->getExecutedUnavailableMigrations()) > 0) {
            throw new UnknownDatabase();
        }
        $new = $this->df->getMigrationStatusCalculator()->getNewMigrations();
        if (0 === \count($new)) {
            return 0;
        }
        $plan = $this->df->getMigrationPlanCalculator()->getPlanUntilVersion($this->df->getVersionAliasResolver()->resolveVersionAlias('latest'));
        $this->df->getMigrator()->migrate($plan, new MigratorConfiguration());

        return \count($new);
    }
}
