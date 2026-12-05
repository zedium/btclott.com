<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Draw;
use App\Enum\DrawStatus;
use App\Service\Market\BtcUsdtPriceProvider;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:market-price:refresh',
    description: 'Refresh the BTC/USDT price and update the active draw target.'
)]
final class RefreshBtcUsdtPriceCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BtcUsdtPriceProvider $priceProvider
    ) {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        $lockPath = sys_get_temp_dir() . '/btclott-market-price-refresh.lock';
        $lockHandle = fopen($lockPath, 'c');

        if ($lockHandle === false) {
            $io->error('Unable to create the price refresh lock file.');

            return Command::FAILURE;
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);

            $io->comment('Another price refresh is already running.');

            return Command::SUCCESS;
        }

        try {
            $draw = $this->entityManager
                ->getRepository(Draw::class)
                ->findOneBy(
                    ['status' => DrawStatus::ACTIVE],
                    ['startedAt' => 'DESC']
                );

            if (!$draw instanceof Draw) {
                $io->comment('No active draw found. Nothing to update.');

                return Command::SUCCESS;
            }

            $price = $this->priceProvider->getCurrentPrice();

            $updatedAt = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $draw->updateMarketPrice(
                $price,
                'binance',
                $updatedAt
            );

            $this->entityManager->flush();

            $io->success([
                'BTC/USDT price updated successfully.',
                'Draw: ' . $draw->getSlug(),
                'BTC/USDT: ' . $price,
                'New target: ' . $draw->getTargetUsdt() . ' USDT',
                'Updated at: ' . $updatedAt->format('Y-m-d H:i:s') . ' UTC',
            ]);

            return Command::SUCCESS;

        } catch (\Throwable $e) {
            $io->error('Price refresh failed: ' . $e->getMessage());

            return Command::FAILURE;

        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }
}
