<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Draw;
use App\Entity\Package;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/draw/{drawId}/packages', name: 'app_admin_draw_packages_')]
final class PackageController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(
        string $drawId,
        EntityManagerInterface $entityManager
    ): Response {
        $draw = $this->findDraw($entityManager, $drawId);

        $packages = $entityManager->getRepository(Package::class)->findBy(
            ['draw' => $draw],
            ['sortOrder' => 'ASC', 'id' => 'ASC']
        );

        return $this->render('admin/package/index.html.twig', [
            'draw' => $draw,
            'packages' => $packages,
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        string $drawId,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        $draw = $this->findDraw($entityManager, $drawId);

        $data = [
            'code' => '',
            'name' => '',
            'description' => '',
            'ticket_quantity' => '12',
            'price_usdt' => '',
            'sort_order' => '0',
            'is_active' => true,
            'is_featured' => false,
        ];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(
                'admin_package_create_' . $draw->getId(),
                $this->stringValue($request->request->get('_token'))
            )) {
                throw $this->createAccessDeniedException('درخواست معتبر نیست.');
            }

            $data = $this->readFormData($request);

            try {
                $package = new Package(
                    $draw,
                    $data['code'],
                    $data['name'],
                    $this->positiveInteger($data['ticket_quantity'], 'تعداد بلیت'),
                    $data['price_usdt']
                );

                $package->updateDetails(
                    $data['name'],
                    $data['description'],
                    $this->positiveInteger($data['ticket_quantity'], 'تعداد بلیت'),
                    $data['price_usdt']
                );

                $package->setSortOrder(
                    $this->nonNegativeInteger($data['sort_order'], 'ترتیب نمایش')
                );

                $package->setFeatured($data['is_featured']);

                if (!$data['is_active']) {
                    $package->deactivate();
                }

                $entityManager->persist($package);
                $entityManager->flush();

                $this->addFlash('success', 'پکیج با موفقیت ایجاد شد.');

                return $this->redirectToRoute('app_admin_draw_packages_index', [
                    'drawId' => $draw->getId(),
                ]);
            } catch (UniqueConstraintViolationException) {
                $this->addFlash('error', 'این کد پکیج قبلاً استفاده شده است.');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('admin/package/form.html.twig', [
            'draw' => $draw,
            'package' => null,
            'data' => $data,
            'pageTitle' => 'ایجاد پکیج جدید',
            'csrfTokenId' => 'admin_package_create_' . $draw->getId(),
        ]);
    }

    #[Route('/{packageId}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(
        string $drawId,
        string $packageId,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        $draw = $this->findDraw($entityManager, $drawId);
        $package = $this->findPackage($entityManager, $draw, $packageId);

        $data = [
            'name' => $package->getName(),
            'description' => $package->getDescription() ?? '',
            'ticket_quantity' => (string) $package->getTicketQuantity(),
            'price_usdt' => $package->getPriceUsdt(),
            'sort_order' => (string) $package->getSortOrder(),
            'is_active' => $package->isActive(),
            'is_featured' => $package->isFeatured(),
        ];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(
                'admin_package_edit_' . $package->getId(),
                $this->stringValue($request->request->get('_token'))
            )) {
                throw $this->createAccessDeniedException('درخواست معتبر نیست.');
            }

            $data = $this->readFormData($request);

            try {
                $package->updateDetails(
                    $data['name'],
                    $data['description'],
                    $this->positiveInteger($data['ticket_quantity'], 'تعداد بلیت'),
                    $data['price_usdt']
                );

                $package->setSortOrder(
                    $this->nonNegativeInteger($data['sort_order'], 'ترتیب نمایش')
                );

                $package->setFeatured($data['is_featured']);

                if ($data['is_active']) {
                    $package->activate();
                } else {
                    $package->deactivate();
                }

                $entityManager->flush();

                $this->addFlash('success', 'پکیج با موفقیت ویرایش شد.');

                return $this->redirectToRoute('app_admin_draw_packages_index', [
                    'drawId' => $draw->getId(),
                ]);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('admin/package/form.html.twig', [
            'draw' => $draw,
            'package' => $package,
            'data' => $data,
            'pageTitle' => 'ویرایش پکیج',
            'csrfTokenId' => 'admin_package_edit_' . $package->getId(),
        ]);
    }

    #[Route('/{packageId}/toggle', name: 'toggle', methods: ['POST'])]
    public function toggle(
        string $drawId,
        string $packageId,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        $draw = $this->findDraw($entityManager, $drawId);
        $package = $this->findPackage($entityManager, $draw, $packageId);

        if (!$this->isCsrfTokenValid(
            'admin_package_toggle_' . $package->getId(),
            $this->stringValue($request->request->get('_token'))
        )) {
            throw $this->createAccessDeniedException('درخواست معتبر نیست.');
        }

        if ($package->isActive()) {
            $package->deactivate();
            $this->addFlash('success', 'پکیج غیرفعال شد.');
        } else {
            $package->activate();
            $this->addFlash('success', 'پکیج فعال شد.');
        }

        $entityManager->flush();

        return $this->redirectToRoute('app_admin_draw_packages_index', [
            'drawId' => $draw->getId(),
        ]);
    }

    private function findDraw(
        EntityManagerInterface $entityManager,
        string $drawId
    ): Draw {
        $draw = $entityManager->getRepository(Draw::class)->find($drawId);

        if (!$draw instanceof Draw) {
            throw $this->createNotFoundException('قرعه‌کشی موردنظر پیدا نشد.');
        }

        return $draw;
    }

    private function findPackage(
        EntityManagerInterface $entityManager,
        Draw $draw,
        string $packageId
    ): Package {
        $package = $entityManager->getRepository(Package::class)->findOneBy([
            'id' => $packageId,
            'draw' => $draw,
        ]);

        if (!$package instanceof Package) {
            throw $this->createNotFoundException(
                'پکیج موردنظر در این قرعه‌کشی پیدا نشد.'
            );
        }

        return $package;
    }

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     description: string,
     *     ticket_quantity: string,
     *     price_usdt: string,
     *     sort_order: string,
     *     is_active: bool,
     *     is_featured: bool
     * }
     */
    private function readFormData(Request $request): array
    {
        return [
            'code' => $this->stringValue($request->request->get('code')),
            'name' => $this->stringValue($request->request->get('name')),
            'description' => $this->stringValue($request->request->get('description')),
            'ticket_quantity' => $this->stringValue(
                $request->request->get('ticket_quantity')
            ),
            'price_usdt' => $this->stringValue(
                $request->request->get('price_usdt')
            ),
            'sort_order' => $this->stringValue(
                $request->request->get('sort_order', '0')
            ),
            'is_active' => $request->request->has('is_active'),
            'is_featured' => $request->request->has('is_featured'),
        ];
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function positiveInteger(string $value, string $field): int
    {
        if (!preg_match('/^[1-9]\d*$/D', $value)) {
            throw new \InvalidArgumentException(
                $field . ' باید یک عدد صحیح بزرگ‌تر از صفر باشد.'
            );
        }

        $number = filter_var($value, FILTER_VALIDATE_INT);

        if ($number === false || $number < 1) {
            throw new \InvalidArgumentException(
                $field . ' خارج از محدوده مجاز است.'
            );
        }

        return $number;
    }

    private function nonNegativeInteger(string $value, string $field): int
    {
        if (!preg_match('/^(0|[1-9]\d*)$/D', $value)) {
            throw new \InvalidArgumentException(
                $field . ' باید یک عدد صحیح صفر یا بزرگ‌تر باشد.'
            );
        }

        $number = filter_var($value, FILTER_VALIDATE_INT);

        if ($number === false || $number < 0) {
            throw new \InvalidArgumentException(
                $field . ' خارج از محدوده مجاز است.'
            );
        }

        return $number;
    }
}
