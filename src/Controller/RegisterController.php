<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class RegisterController extends AbstractController
{
    #[Route('/register', name: 'app_register', methods: ["GET"])]
    public function register(): Response
    {
        return $this->render('register/register.html.twig', [

        ]);
    }

    #[Route('/register', name: 'app_register_post', methods: ["POST"])]
    public function register_post(Request $request, UserPasswordHasherInterface $userPasswordHasher, EntityManagerInterface $entityManager): Response
    {

        $is_ok = true;
        $error_messages = [];
        if(!$request->request->has('name') || empty($request->request->get('name'))){
            $is_ok = false;
            $this->addFlash('error',"Name could not be empty");
        }
        if(!$request->request->has('email') || empty($request->request->get('email')) ){
            $is_ok = false;
            $this->addFlash('error',"Email could not be empty");
        }
        if(!$request->request->has('password') || empty($request->request->get('password'))){
            $is_ok = false;
            $this->addFlash('error',"Password could not be empty");
        }
        if($request->request->get('password') != $request->request->get('passwordconfirmation')){
            $is_ok = false;
            $this->addFlash('error',"Password does not match");
        }
        if(!$request->request->has('terms')){
            $is_ok = false;
            $this->addFlash('error',"Please accept terms and conditions");
        }

        $name = $request->request->get('name');
        $email = $request->request->get('email');
        $password = $request->request->get('password');


        if($is_ok){

            $user = new User();

            $user->setPassword(
                $userPasswordHasher->hashPassword(
                    $user,
                    $password
                )
            );
            $user->setRoles(['ROLE_USER']);
            $user->setType(0 /*$form->get('type')->getData()*/);
            $user->setStatus(1);

            $this->addFlash('success', "Success");
        }



        return $this->render('register/register.html.twig', [

        ]);
    }
}
