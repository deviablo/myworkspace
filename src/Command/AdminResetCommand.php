<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Service\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'workspace:admin-reset', description: 'Resets password and second factor of a person and prints a new setup link')]
final class AdminResetCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Access $access, private readonly TranslatorInterface $t)
    {
        parent::__construct();
    }

    private function say(string $id): string { return $this->t->trans($id, locale: $this->em->find(WorkspaceSettings::class, 1)?->getLanguage() ?? 'de'); }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Username')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Address of the workspace, for example https://workspace.example.org', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $m = $this->em->getRepository(Member::class)->findOneBy(['login' => mb_strtolower((string) $input->getArgument('login'))]);
        if (!$m instanceof Member) {
            $io->error($this->say('command.no_login'));

            return Command::FAILURE;
        }
        $token = $this->access->reset($m);
        $io->success($this->say('command.reset_done'));
        $io->writeln(rtrim((string) $input->getOption('url'), '/').'/invite/'.$token);

        return Command::SUCCESS;
    }
}
