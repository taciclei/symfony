<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App;

use App\Entity\Category;
use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\Attribute\Required;
use Twig\Environment;

final class Products
{
    #[Required]
    public EntityManagerInterface $em;
    private Environment $view;

    #[Required]
    public function setView(Environment $view): void
    {
        $this->view = $view;
    }

    public function index(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $name = trim($request->request->getString('name'));
            if ('' === $name) {
                return new Response('invalid', 422);
            }
            $product = new Product($name, new Category('books'));
            $this->em->wrapInTransaction(static fn ($em) => $em->persist($product));

            return new RedirectResponse('/products/'.$product->id, 303);
        }

        return new Response($this->view->render('products.html.twig', ['rows' => $this->em->getRepository(Product::class)->findBy([], ['id' => 'ASC'])]));
    }

    public function item(Request $request, int $id): Response
    {
        $product = $this->em->find(Product::class, $id) ?? throw new NotFoundHttpException();
        if ($request->isMethod('DELETE')) {
            $this->em->wrapInTransaction(static fn ($em) => $em->remove($product));

            return new Response('', 204);
        }
        if ($request->isMethod('PUT')) {
            $product->name = $request->request->getString('name');
            $this->em->flush();
        }

        return new Response($this->view->render('products.html.twig', ['rows' => [$product]]));
    }
}
