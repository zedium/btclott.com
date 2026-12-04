<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Draw;
use App\Entity\Ticket;
use App\Enum\DrawStatus;
use App\Enum\TicketStatus;
use App\Service\Market\BtcUsdtPriceProvider;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/admin/draw')]
final class DrawController extends AbstractController
{
    #[Route('', name: 'app_admin_draw', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        $draws = $em->getRepository(Draw::class)->findBy(
            [],
            ['createdAt' => 'DESC']
        );

        $rows = [];

        foreach ($draws as $draw) {
            $rows[] = [
                'draw' => $draw,
                'statusLabel' => $this->statusLabel($draw->getStatus()),
            ];
        }

        return $this->render('admin/draw/index.html.twig', [
            'rows' => $rows,
        ]);
    }

    #[Route('/new', name: 'app_admin_draw_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $draw = new Draw();
        $errors = [];

        if ($request->isMethod('POST')) {
            $this->validateCsrf($request, 'draw_create');

            $slug = strtolower(trim($request->request->getString('slug')));

            $existing = $em->getRepository(Draw::class)->findOneBy([
                'slug' => $slug,
            ]);

            if ($existing !== null) {
                $errors[] = 'این شناسه قبلاً برای یک قرعه‌کشی استفاده شده است.';
            } else {
                try {
                    $this->populateDraw($draw, $request);

                    $em->persist($draw);
                    $em->flush();

                    $this->addFlash('success', 'قرعه‌کشی با موفقیت ایجاد شد.');

                    return $this->redirectToRoute('app_admin_draw');
                } catch (\InvalidArgumentException|\DomainException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        return $this->render('admin/draw/new.html.twig', [
            'draw' => $draw,
            'errors' => $errors,
        ]);
    }

    #[Route(
        '/{id}',
        name: 'app_admin_draw_show',
        requirements: ['id' => '\d+'],
        methods: ['GET']
    )]
    public function show(
        string $id,
        EntityManagerInterface $em
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        $eligibleTickets = [];

        if ($draw->getStatus() === DrawStatus::STOPPED) {
            $eligibleTickets = $em->getRepository(Ticket::class)->findBy(
                [
                    'draw' => $draw,
                    'status' => TicketStatus::ACTIVE,
                ],
                [
                    'ticketNumber' => 'ASC',
                ]
            );
        }

        return $this->render('admin/draw/show.html.twig', [
            'draw' => $draw,
            'statusLabel' => $this->statusLabel($draw->getStatus()),
            'eligibleTickets' => $eligibleTickets,
        ]);
    }

    #[Route(
        '/{id}/edit',
        name: 'app_admin_draw_edit',
        requirements: ['id' => '\d+'],
        methods: ['GET', 'POST']
    )]
    public function edit(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        if ($draw->getStatus() !== DrawStatus::DRAFT) {
            throw $this->createAccessDeniedException(
                'فقط قرعه‌کشی‌های پیش‌نویس قابل ویرایش هستند.'
            );
        }

        $errors = [];

        if ($request->isMethod('POST')) {
            $this->validateCsrf($request, 'draw_edit_' . $draw->getId());

            $slug = strtolower(trim($request->request->getString('slug')));

            $existing = $em->getRepository(Draw::class)->findOneBy([
                'slug' => $slug,
            ]);

            if (
                $existing !== null
                && $existing->getId() !== $draw->getId()
            ) {
                $errors[] = 'این شناسه قبلاً برای یک قرعه‌کشی دیگر استفاده شده است.';
            } else {
                try {
                    $this->populateDraw($draw, $request);

                    $em->flush();

                    $this->addFlash('success', 'تغییرات با موفقیت ذخیره شدند.');

                    return $this->redirectToRoute('app_admin_draw_show', [
                        'id' => $draw->getId(),
                    ]);
                } catch (\InvalidArgumentException|\DomainException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        return $this->render('admin/draw/edit.html.twig', [
            'draw' => $draw,
            'errors' => $errors,
        ]);
    }

    #[Route(
        '/{id}/activate',
        name: 'app_admin_draw_activate',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function activate(
        string $id,
        Request $request,
        EntityManagerInterface $em,
        BtcUsdtPriceProvider $priceProvider
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        $this->validateCsrf($request, 'draw_activate_' . $draw->getId());

        if ($draw->getStatus() !== DrawStatus::DRAFT) {
            $this->addFlash(
                'danger',
                'فقط قرعه‌کشی‌های پیش‌نویس قابل فعال‌سازی هستند.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        try {
            $price = $priceProvider->getCurrentPrice();

            $draw->updateMarketPrice(
                $price,
                'binance',
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            );

            $draw->activate();

            $em->flush();

            $this->addFlash(
                'success',
                'قرعه‌کشی با موفقیت فعال شد. نرخ BTC/USDT: ' . $price
            );
        } catch (\InvalidArgumentException|\DomainException|\RuntimeException $e) {
            $this->addFlash(
                'danger',
                'فعال‌سازی انجام نشد: ' . $e->getMessage()
            );
        }

        return $this->redirectToRoute('app_admin_draw_show', [
            'id' => $draw->getId(),
        ]);
    }

    #[Route(
        '/{id}/stop',
        name: 'app_admin_draw_stop',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function stop(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        $this->validateCsrf($request, 'draw_stop_' . $draw->getId());

        if ($draw->getStatus() !== DrawStatus::ACTIVE) {
            $this->addFlash(
                'danger',
                'فقط قرعه‌کشی‌های فعال قابل توقف هستند.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        try {
            $draw->stop();

            $em->flush();

            $this->addFlash(
                'success',
                'قرعه‌کشی متوقف شد و نرخ و هدف نهایی ثبت شدند.'
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            $this->addFlash(
                'danger',
                'توقف قرعه‌کشی انجام نشد: ' . $e->getMessage()
            );
        }

        return $this->redirectToRoute('app_admin_draw_show', [
            'id' => $draw->getId(),
        ]);
    }

    #[Route(
        '/{id}/cancel',
        name: 'app_admin_draw_cancel',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function cancel(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        $this->validateCsrf($request, 'draw_cancel_' . $draw->getId());

        if (!in_array(
            $draw->getStatus(),
            [DrawStatus::DRAFT, DrawStatus::ACTIVE],
            true
        )) {
            $this->addFlash(
                'danger',
                'این قرعه‌کشی در وضعیت فعلی قابل لغو نیست.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        try {
            $draw->cancel();

            $em->flush();

            $this->addFlash(
                'success',
                'قرعه‌کشی با موفقیت لغو شد.'
            );
        } catch (\LogicException $e) {
            $this->addFlash(
                'danger',
                'لغو قرعه‌کشی انجام نشد: ' . $e->getMessage()
            );
        }

        return $this->redirectToRoute('app_admin_draw_show', [
            'id' => $draw->getId(),
        ]);
    }

    #[Route(
        '/{id}/complete',
        name: 'app_admin_draw_complete',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function complete(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $draw = $em->getRepository(Draw::class)->find($id);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        $this->validateCsrf($request, 'draw_complete_' . $draw->getId());

        if ($draw->getStatus() !== DrawStatus::STOPPED) {
            $this->addFlash(
                'danger',
                'فقط قرعه‌کشی متوقف‌شده قابلیت اعلام برنده دارد.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        $ticketId = $request->request->getString('ticket_id');

        if ($ticketId === '') {
            $this->addFlash(
                'danger',
                'باید یک بلیت برای انتخاب برنده مشخص کنید.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        $ticket = $em->getRepository(Ticket::class)->find($ticketId);

        if (!$ticket instanceof Ticket) {
            $this->addFlash(
                'danger',
                'بلیت انتخاب‌شده پیدا نشد.'
            );

            return $this->redirectToRoute('app_admin_draw_show', [
                'id' => $draw->getId(),
            ]);
        }

        try {
            // خود Entity مالک اعتبارسنجی تعلق بلیت به Draw و ACTIVE بودن آن است.
            $draw->complete($ticket);

            $em->flush();

            $this->addFlash(
                'success',
                'بلیت ' . $ticket->getTicketNumber() . ' به‌عنوان برنده ثبت شد.'
            );
        } catch (\LogicException $e) {
            $this->addFlash(
                'danger',
                'ثبت برنده انجام نشد: ' . $e->getMessage()
            );
        }

        return $this->redirectToRoute('app_admin_draw_show', [
            'id' => $draw->getId(),
        ]);
    }

    private function populateDraw(Draw $draw, Request $request): void
    {
        $draw->setSlug($request->request->getString('slug'));
        $draw->setTitle($request->request->getString('title'));

        $description = $request->request->getString('description');

        $draw->setDescription(
            $description !== '' ? $description : null
        );

        $draw->setPrizeBtc(
            $request->request->getString('prize_btc')
        );

        $draw->setTargetMultiplier(
            $request->request->getString('target_multiplier')
        );
    }

    private function validateCsrf(Request $request, string $tokenId): void
    {
        $token = $request->request->getString('_token');

        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new AccessDeniedException('درخواست نامعتبر است.');
        }
    }

    private function statusLabel(DrawStatus $status): string
    {
        return match ($status) {
            DrawStatus::DRAFT => 'پیش‌نویس',
            DrawStatus::ACTIVE => 'فعال',
            DrawStatus::STOPPED => 'متوقف‌شده',
            DrawStatus::COMPLETED => 'تکمیل‌شده',
            DrawStatus::CANCELLED => 'لغوشده',
        };
    }
}
