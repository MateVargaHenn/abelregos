<?php

declare(strict_types=1);

namespace AbelRegos\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

final class HashPasswordCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if (!$input->isInteractive()) {
            $errors->writeln('Interaktív terminál szükséges. Futtasd közvetlenül: php bin/hash-password.php');
            return self::FAILURE;
        }

        // Keep the prompt in Composer's process without relying on subprocess STDIN forwarding.
        $question = new Question('Jelszó: ');
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setTrimmable(false);
        $password = (new QuestionHelper())->ask($input, $output, $question);
        if ($password === null) {
            $errors->writeln('Nem érkezett jelszó.');
            return self::FAILURE;
        }

        // Preserve password spaces; remove only the terminal's line ending.
        $password = rtrim($password, "\r\n");
        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors->writeln('12–72 bájt hosszú jelszó szükséges.');
            return self::FAILURE;
        }

        $output->writeln(password_hash($password, PASSWORD_DEFAULT));

        return self::SUCCESS;
    }
}
