<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Package;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/admin/packages', name: 'app_admin_package_')]
final class PackageController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        $packages = $em->getRepository(Package::class)->findBy(
            [],
            [
                'sortOrder' => 'ASC',
                'createdAt' => 'DESC',
            ]
        );

        return $this->render('admin/package/index.html.twig', [
            'packages' => $packages,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $errors = [];

        $formData = [
            'code' => '',
            'name' => '',
            'description' => '',
            'ticket_quantity' => '10',
            'price_usdt' => '',
            'is_featured' => false,
            'sort_order' => '0',
        ];

        if ($request->isMethod('POST')) {
            $this->validateCsrf($request, 'package_create');

            $formData = $this->readFormData($request);

            try {
                $code = strtolower(trim($formData['code']));

                $existing = $em->getRepository(Package::class)->findOneBy([
                    'code' => $code,
                ]);

                if ($existing !== null) {
                    throw new \InvalidArgumentException(
                        'این کد قبلاً برای یک پکیج استفاده شده است.'
                    );
                }

                $ticketQuantity = $this->parseInteger(
                    $formData['ticket_quantity'],
                    'تعداد بلیت باید یک عدد صحیح بزرگ‌تر از صفر باشد.',
                    1
                );

                $sortOrder = $this->parseInteger(
                    $formData['sort_order'],
                    'ترتیب نمایش باید یک عدد صحیح صفر یا بزرگ‌تر باشد.',
                    0
                );

                $package = new Package(
                    $code,
                    $formData['name'],
                    $ticketQuantity,
                    $formData['price_usdt']
                );

                $package->updateDetails(
                    $formData['name'],
                    $formData['description'],
                    $ticketQuantity,
                    $formData['price_usdt']
                );

                $package->setFeatured($formData['is_featured']);
                $package->setSortOrder($sortOrder);

                $em->persist($package);
                $em->flush();

                $this->addFlash('success', 'پکیج با موفقیت ایجاد شد.');

                return $this->redirectToRoute('app_admin_package_index');
            } catch (\InvalidArgumentException|\DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return $this->render('admin/package/new.html.twig', [
            'formData' => $formData,
            'errors' => $errors,
        ]);
    }

    #[Route(
        '/{id}/edit',
        name: 'edit',
        requirements: ['id' => '\d+'],
        methods: ['GET', 'POST']
    )]
    public function edit(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $package = $em->getRepository(Package::class)->find($id);

        if (!$package instanceof Package) {
            throw $this->createNotFoundException('پکیج موردنظر پیدا نشد.');
        }

        $errors = [];

        $formData = [
            'name' => $package->getName(),
            'description' => $package->getDescription() ?? '',
            'ticket_quantity' => (string) $package->getTicketQuantity(),
            'price_usdt' => $package->getPriceUsdt(),
            'is_featured' => $package->isFeatured(),
            'sort_order' => (string) $package->getSortOrder(),
        ];

        if ($request->isMethod('POST')) {
            $this->validateCsrf(
                $request,
                'package_edit_' . $package->getId()
            );

            $formData = $this->readFormData($request, false);

            try {
                $ticketQuantity = $this->parseInteger(
                    $formData['ticket_quantity'],
                    'تعداد بلیت باید یک عدد صحیح بزرگ‌تر از صفر باشد.',
                    1
                );

                $sortOrder = $this->parseInteger(
                    $formData['sort_order'],
                    'ترتیب نمایش باید یک عدد صحیح صفر یا بزرگ‌تر باشد.',
                    0
                );

                $package->updateDetails(
                    $formData['name'],
                    $formData['description'],
                    $ticketQuantity,
                    $formData['price_usdt']
                );

                $package->setFeatured($formData['is_featured']);
                $package->setSortOrder($sortOrder);

                $em->flush();

                $this->addFlash(
                    'success',
                    'تغییرات پکیج با موفقیت ذخیره شدند.'
                );

                return $this->redirectToRoute('app_admin_package_index');
            } catch (\InvalidArgumentException|\DomainException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return $this->render('admin/package/edit.html.twig', [
            'package' => $package,
            'formData' => $formData,
            'errors' => $errors,
        ]);
    }

    #[Route(
        '/{id}/toggle',
        name: 'toggle',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function toggle(
        string $id,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $package = $em->getRepository(Package::class)->find($id);

        if (!$package instanceof Package) {
            throw $this->createNotFoundException('پکیج موردنظر پیدا نشد.');
        }

        $this->validateCsrf(
            $request,
            'package_toggle_' . $package->getId()
        );

        if ($package->isActive()) {
            $package->deactivate();
            $message = 'پکیج غیرفعال شد.';
        } else {
            $package->activate();
            $message = 'پکیج فعال شد.';
        }

        $em->flush();

        $this->addFlash('success', $message);

        return $this->redirectToRoute('app_admin_package_index');
    }

    private function readFormData(
        Request $request,
        bool $includeCode = true
    ): array {
        return [
            'code' => $includeCode
                ? strtolower(trim($request->request->getString('code')))
                : '',
            'name' => trim($request->request->getString('name')),
            'description' => trim(
                $request->request->getString('description')
            ),
            'ticket_quantity' => trim(
                $request->request->getString('ticket_quantity')
            ),
            'price_usdt' => trim(
                $request->request->getString('price_usdt')
            ),
            'is_featured' => $request->request->getBoolean('is_featured'),
            'sort_order' => trim(
                $request->request->getString('sort_order')
            ),
        ];
    }

    private function parseInteger(
        string $value,
        string $errorMessage,
        int $minimum
    ): int {
        if (!preg_match('/^\d+$/D', $value)) {
            throw new \InvalidArgumentException($errorMessage);
        }

        $number = filter_var($value, FILTER_VALIDATE_INT);

        if ($number === false || $number < $minimum) {
            throw new \InvalidArgumentException($errorMessage);
        }

        return $number;
    }

    private function validateCsrf(
        Request $request,
        string $tokenId
    ): void {
        $token = $request->request->getString('_token');

        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new AccessDeniedException('درخواست نامعتبر است.');
        }
    }
}
