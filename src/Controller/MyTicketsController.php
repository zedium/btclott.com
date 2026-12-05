<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Enum\OrderStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class MyTicketsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
                #[Autowire(service: 'limiter.my_tickets_recovery')]
        private readonly RateLimiterFactory $recoveryLimiter,
    ) {
    }

    #[Route('/my-tickets', name: 'app_my_tickets', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $order = null;
        $tickets = [];
        $error = null;
        $submittedPublicId = '';
        $httpStatus = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            $submittedPublicId = strtolower(trim(
                (string) $request->request->get('order_id', '')
            ));

            $recoveryCode = strtolower(trim(
                (string) $request->request->get('recovery_code', '')
            ));

            $csrfValue = (string) $request->request->get('_token', '');

            if (!$this->csrfTokenManager->isTokenValid(
                new CsrfToken('my_tickets_recovery', $csrfValue)
            )) {
                $error = 'Your request could not be verified. Please refresh the page and try again.';
            } else {
                $limiter = $this->recoveryLimiter->create(
                    $request->getClientIp() ?? 'unknown'
                );

                $limit = $limiter->consume(1);

                if (!$limit->isAccepted()) {
                    $error = 'Too many attempts. Please wait before trying again.';
                    $httpStatus = Response::HTTP_TOO_MANY_REQUESTS;
                } elseif (
                    !preg_match('/^[a-f0-9]{32}$/D', $submittedPublicId)
                    || !preg_match('/^[a-f0-9]{64}$/D', $recoveryCode)
                ) {
                    $error = 'The Order ID or Recovery Code is incorrect.';
                } else {
                    /** @var Order|null $candidate */
                    $candidate = $this->entityManager
                        ->getRepository(Order::class)
                        ->findOneBy(['publicId' => $submittedPublicId]);

                    if (
                        $candidate === null
                        || !$candidate->verifyRecoveryCode($recoveryCode)
                    ) {
                        $error = 'The Order ID or Recovery Code is incorrect.';
                    } else {
                        $order = $candidate;

                        if ($order->getStatus() === OrderStatus::PAID) {
                            $tickets = $order->getTickets()->toArray();
                        }
                    }
                }
            }
        }

        $response = $this->render(
            'my_tickets/index.html.twig',
            [
                'order' => $order,
                'tickets' => $tickets,
                'error' => $error,
                'submittedPublicId' => $submittedPublicId,
            ],
            new Response('', $httpStatus)
        );

        $response->headers->set(
            'Cache-Control',
            'no-store, no-cache, must-revalidate, private'
        );
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
