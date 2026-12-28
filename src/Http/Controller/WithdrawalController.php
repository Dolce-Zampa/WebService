<?php

declare(strict_types=1);

namespace PS\Webservice\Http\Controller;

use PS\Webservice\Service\Withdrawal\WithdrawalException;
use PS\Webservice\Service\Withdrawal\WithdrawalService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class WithdrawalController
{
    public function __construct(private readonly WithdrawalService $withdrawals) {}

    public function order(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->orderView($this->withdrawals->customerOrder($this->id($args['orderId'] ?? null), $this->sub($request))));
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(function () use ($request): array {
            $body = $this->body($request);
            return $this->withdrawals->submit($this->withdrawals->customerOrder($this->id($body['order_id'] ?? null), $this->sub($request)), $body);
        });
    }

    public function guestLink(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(function () use ($request): array {
            $body = $this->body($request);
            $reference = is_string($body['order_reference'] ?? null) ? $body['order_reference'] : '';
            $email = is_string($body['email'] ?? null) ? $body['email'] : '';
            $server = $request->getServerParams();
            $this->withdrawals->requestGuestLink($reference, $email, (string) ($server['REMOTE_ADDR'] ?? 'unknown'));
            return ['message' => 'Se i dati corrispondono a un ordine, riceverai un collegamento al recapito indicato.'];
        }, 202);
    }

    public function guest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->orderView($this->withdrawals->guestOrder($request->getHeaderLine('X-Withdrawal-Token'))));
    }

    public function submitGuest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->submit($this->withdrawals->guestOrder($request->getHeaderLine('X-Withdrawal-Token')), $this->body($request)));
    }

    public function sellerList(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->operations($this->withdrawals->sellerId($this->sub($request)), $this->page($request)));
    }

    public function sellerUpdate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->updateOperation((string) $args['id'], $this->body($request), $this->sub($request), $this->withdrawals->sellerId($this->sub($request))));
    }

    public function adminList(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->run(function () use ($request): array {
            $this->employee($request);
            return $this->withdrawals->operations(null, $this->page($request));
        });
    }

    public function adminUpdate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->updateOperation((string) $args['id'], $this->body($request), $this->employee($request)));
    }

    public function adminAssign(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->run(fn () => $this->withdrawals->assignSeller((string) $args['id'], $this->body($request), $this->employee($request)));
    }

    private function page(ServerRequestInterface $request): int
    {
        return max(1, min(1000000, (int) ($request->getQueryParams()['page'] ?? 1)));
    }

    private function employee(ServerRequestInterface $request): string
    {
        $identity = $request->getAttribute('financial_employee');
        if (!is_array($identity) || empty($identity['employee_id'])) throw new WithdrawalException('Accesso operatore richiesto.', 401);
        return 'employee:' . (int) $identity['employee_id'];
    }

    private function sub(ServerRequestInterface $request): string
    {
        $sub = $request->getAttribute('user_id');
        if (!is_string($sub) || $sub === '') throw new WithdrawalException('Autenticazione richiesta.', 401);
        return $sub;
    }

    private function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new WithdrawalException('Ordine non trovato.', 404);
        return (int) $id;
    }

    private function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) throw new WithdrawalException('Dati non validi.', 422);
        return $body;
    }

    private function run(callable $action, int $status = 200): ResponseInterface
    {
        try {
            $data = $action();
            if (array_key_exists('created', $data)) {
                $status = $data['created'] ? 201 : 200;
                unset($data['created']);
            }
            return response($data, $status)->withHeader('Cache-Control', 'private, no-store')->withHeader('Referrer-Policy', 'no-referrer');
        } catch (WithdrawalException $error) {
            return response(['error' => $error->getMessage()], $error->getCode())->withHeader('Cache-Control', 'private, no-store');
        }
    }
}
