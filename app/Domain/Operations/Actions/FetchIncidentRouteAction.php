<?php

declare(strict_types=1);

namespace App\Domain\Operations\Actions;

use App\Integrations\Traccar\DTOs\TraccarRoutePoint;
use App\Integrations\Traccar\Exceptions\TraccarException;
use App\Integrations\Traccar\TraccarService;
use App\Models\Incident;
use App\Support\Operations\IncidentRouteContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use RuntimeException;

final class FetchIncidentRouteAction
{
    public function __construct(private readonly TraccarService $traccar) {}

    /**
     * Retorna os pontos históricos de percurso de uma ocorrência para replay no mapa.
     *
     * @return Collection<int, TraccarRoutePoint>
     *
     * @throws RuntimeException se a viatura não tiver device_id ou intervalo incompleto
     */
    public function execute(Incident $incident): Collection
    {
        $route = IncidentRouteContext::for($incident);

        if ($route->from === null) {
            throw new RuntimeException(__('Ocorrência sem hora de empenho registrada.'));
        }

        if ($route->dispatch === null) {
            throw new RuntimeException(__('Ocorrência sem despacho registrado.'));
        }

        if (! $route->hasDevice()) {
            throw new RuntimeException(__('Viatura sem vínculo com device Traccar.'));
        }

        if ($route->to === null) {
            throw new RuntimeException(__('Ocorrência sem hora de retorno registrada para consultar o percurso.'));
        }

        $deviceId = (int) $route->vehicle?->device_id;

        try {
            return $this->traccar->route($deviceId, $route->from, $route->to);
        } catch (TraccarException $e) {
            throw new RuntimeException($this->resolveTraccarMessage($e));
        } catch (ConnectionException) {
            throw new RuntimeException(__('Traccar indisponível ou tempo de resposta esgotado.'));
        }
    }

    private function resolveTraccarMessage(TraccarException $exception): string
    {
        if ($exception->isUnauthorized()) {
            return (string) __('Não foi possível autenticar no Traccar.');
        }

        if ($exception->isTimeout()) {
            return (string) __('Traccar indisponível ou tempo de resposta esgotado.');
        }

        if ($exception->statusCode === 400) {
            return (string) __('Intervalo de percurso inválido para consulta no Traccar.');
        }

        if ($exception->statusCode === 403) {
            return (string) __('Usuário Traccar sem permissão para relatórios de rota.');
        }

        if ($exception->statusCode === 404) {
            return (string) __('Device Traccar não encontrado para esta viatura.');
        }

        return (string) __('Erro ao consultar rota no Traccar.');
    }
}
