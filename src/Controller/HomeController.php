
<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Draw;
use App\Entity\Package;
use App\Entity\Payment;
use App\Entity\Ticket;
use App\Enum\DrawStatus;
use App\Enum\PaymentStatus;
use App\Enum\TicketStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    /**
     * Temporary demo values.
     * Remove these constants when real sales reach the baseline.
     */
    private const DEMO_BASELINE_PROGRESS_PERCENT = '9';
    private const DEMO_BASELINE_TICKETS_SOLD = 4750;

    #[Route('/hi', name: 'app_home1', methods: ['GET'])]
    public function index2(): Response
    {
        return new Response('Hi 2 you');
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $draw = $entityManager->getRepository(Draw::class)
            ->findOneBy(
                ['status' => DrawStatus::ACTIVE],
                ['startedAt' => 'DESC']
            );

        $packages = $entityManager->getRepository(Package::class)
            ->findBy(
                ['isActive' => true],
                ['sortOrder' => 'ASC', 'id' => 'ASC']
            );

        $raisedUsdt = '0.00000000';
        $ticketsSold = 0;
        $progressPercent = 0.0;
        $progressBarPercent = 0.0;

        if ($draw !== null) {
            /*
             * Calculate actual amount raised from finished payments.
             */
            $actualRaisedAmount = $entityManager->getRepository(Payment::class)
                ->createQueryBuilder('payment')
                ->select('SUM(payment.actuallyPaid)')
                ->innerJoin('payment.order', 'customerOrder')
                ->where('customerOrder.draw = :draw')
                ->andWhere('payment.status = :status')
                ->setParameter('draw', $draw)
                ->setParameter('status', PaymentStatus::FINISHED)
                ->getQuery()
                ->getSingleScalarResult();

            $actualRaisedUsdt = $actualRaisedAmount !== null
                ? bcadd((string) $actualRaisedAmount, '0', 8)
                : '0.00000000';

            /*
             * Calculate actual active tickets sold.
             */
            $actualTicketsSold = (int) $entityManager->getRepository(Ticket::class)
                ->createQueryBuilder('ticket')
                ->select('COUNT(ticket.id)')
                ->where('ticket.draw = :draw')
                ->andWhere('ticket.status = :status')
                ->setParameter('draw', $draw)
                ->setParameter('status', TicketStatus::ACTIVE)
                ->getQuery()
                ->getSingleScalarResult();

            /*
             * Apply temporary demo baseline.
             */
            $targetUsdt = $draw->getTargetUsdt();

            $ticketsSold = self::DEMO_BASELINE_TICKETS_SOLD
                + $actualTicketsSold;

            if ($targetUsdt !== null && bccomp($targetUsdt, '0', 8) > 0) {
                // Initial demo amount equivalent to 9% of the draw target.
                $demoBaselineAmount = bcdiv(
                    bcmul($targetUsdt, self::DEMO_BASELINE_PROGRESS_PERCENT, 12),
                    '100',
                    8
                );

                // Add real successful payments to the demo baseline.
                $totalRaised = bcadd(
                    $demoBaselineAmount,
                    $actualRaisedUsdt,
                    8
                );

                $raisedUsdt = $totalRaised;

                // Calculate total progress: demo baseline + actual sales.
                $percentage = bcdiv(
                    bcmul($totalRaised, '100', 12),
                    $targetUsdt,
                    4
                );

                $progressPercent = (float) $percentage;
            } else {
                // Keep the demo progress visible even if no target is configured.
                $raisedUsdt = $actualRaisedUsdt;
                $progressPercent = (float) self::DEMO_BASELINE_PROGRESS_PERCENT;
            }

            // The visual progress bar must stay between 0% and 100%.
            $progressBarPercent = min(
                100.0,
                max(0.0, $progressPercent)
            );
        }

        return $this->render('home/home.html.twig', [
            'draw' => $draw,
            'packages' => $packages,
            'raisedUsdt' => $raisedUsdt,
            'ticketsSold' => $ticketsSold,
            'progressPercent' => $progressPercent,
            'progressBarPercent' => $progressBarPercent,
        ]);
    }
}
