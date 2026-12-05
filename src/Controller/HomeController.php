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

    #[Route('/hi', name: 'app_home1', methods: ['GET'])]
    public function index2(): Response
    {
        return new Response("Hi 2 you");
    }


    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        /*
         * Find the currently active draw.
         */
        $draw = $entityManager
            ->getRepository(Draw::class)
            ->findOneBy(
                ['status' => DrawStatus::ACTIVE],
                ['startedAt' => 'DESC']
            );

        /*
         * Load active packages in their configured display order.
         */
        $packages = $entityManager
            ->getRepository(Package::class)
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
             * Calculate actual received USDT from finished payments.
             *
             * Payment::actuallyPaid represents the amount reported as
             * received by the payment provider.
             */
            $raisedAmount = $entityManager
                ->getRepository(Payment::class)
                ->createQueryBuilder('payment')
                ->select('SUM(payment.actuallyPaid)')
                ->innerJoin('payment.order', 'customerOrder')
                ->where('customerOrder.draw = :draw')
                ->andWhere('payment.status = :status')
                ->setParameter('draw', $draw)
                ->setParameter('status', PaymentStatus::FINISHED)
                ->getQuery()
                ->getSingleScalarResult();

            if ($raisedAmount !== null) {
                $raisedUsdt = bcadd((string) $raisedAmount, '0', 8);
            }

            /*
             * Count issued and active tickets belonging to this draw.
             */
            $ticketsSold = (int) $entityManager
                ->getRepository(Ticket::class)
                ->createQueryBuilder('ticket')
                ->select('COUNT(ticket.id)')
                ->where('ticket.draw = :draw')
                ->andWhere('ticket.status = :status')
                ->setParameter('draw', $draw)
                ->setParameter('status', TicketStatus::ACTIVE)
                ->getQuery()
                ->getSingleScalarResult();

            /*
             * Calculate sales progress against the draw's USDT target.
             */
            $targetUsdt = $draw->getTargetUsdt();

            if (
                $targetUsdt !== null &&
                bccomp($targetUsdt, '0', 8) > 0
            ) {
                $percentage = bcdiv(
                    bcmul($raisedUsdt, '100', 12),
                    $targetUsdt,
                    4
                );

                $progressPercent = (float) $percentage;

                // The visual progress bar must never exceed 100%.
                $progressBarPercent = min(100.0, max(0.0, $progressPercent));
            }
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
