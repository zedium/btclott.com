<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route(path: '/admin/dashboard', name: 'app_admin_dash_')]
    public function index(): Response
    {
        return $this->render('admin/dashboard/home.html.twig', []);
    }
}
