<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api', name: 'api_', format: 'json')]
final class Api extends AbstractController
{
    public function __construct(private Products $products)
    {
    }

    #[Route('/products', name: 'products', methods: 'GET')]
    public function list(#[MapQueryString] Filter $filter = new Filter()): JsonResponse
    {
        return $this->json([
            'items' => $this->products->page($filter),
            'next' => $this->generateUrl('api_products', ['page' => $filter->page + 1, 'sort' => $filter->sort]),
        ]);
    }

    #[Route('/products/{id}', name: 'product', requirements: ['id' => '\d+'], methods: 'GET')]
    public function show(int $id): JsonResponse
    {
        return $this->json($this->products->get($id) ?? throw $this->createNotFoundException());
    }

    #[Route('/orders', name: 'order', methods: 'POST')]
    public function order(#[MapRequestPayload] Order $order): JsonResponse
    {
        $id = $this->products->save($order);

        // The shop has no route for an order.
        return $this->json(['id' => $id, 'lines' => \count($order->lines)], 201, ['Location' => $this->generateUrl('api_product', ['id' => $id])]);
    }
}
