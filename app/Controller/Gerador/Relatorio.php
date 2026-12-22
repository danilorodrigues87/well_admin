<?php

namespace App\Controller\Gerador;

use App\Common\CompanyConfig;
use App\Common\GeradorScope;
use App\Common\Helpers\CrudHelper;
use App\Http\Response;
use App\Model\Entity\TipoResiduo as EntityTipoResiduo;
use App\Service\RelatorioGeradorPdfService;
use App\Service\RelatorioService;
use App\Session\Gerador\Login as GeradorSession;
use App\Utils\View;

class Relatorio extends Page
{
    public static function index($request): string
    {
        $query = $request->getQueryParams();
        $filtros = self::filtros($query);
        $tipoId = (int)$filtros['tipo_residuo_id'];
        $tipo = $tipoId > 0 ? EntityTipoResiduo::getById($tipoId) : null;

        $aviso = '';
        $linhasResumo = '';
        $linhas = '';
        $cabecalho = '';
        $temDados = false;

        if ($tipoId > 0 && !$tipo) {
            $aviso = 'Tipo de resíduo não encontrado.';
        } else {
            $result = self::consultar($filtros);
            if (!$result['ok']) {
                $aviso = $result['message'];
            } else {
                $cabecalho = self::nomeCliente()
                    .' · '.date('d/m/Y', strtotime($result['inicio']))
                    .' a '.date('d/m/Y', strtotime($result['fim']))
                    .' · '.number_format($result['total_kg'], 3, ',', '.')
                    .' kg · '.number_format($result['total_kg'] / 1000, 3, ',', '.')
                    .' t · '.$result['total_coletas'].' coleta(s)';
                if ($result['rows'] === []) {
                    $vazioResumo = '<tr><td colspan="5" class="text-center text-muted">Nenhuma coleta finalizada no período.</td></tr>';
                    $linhasResumo = $vazioResumo;
                    $linhas = '<tr><td colspan="6" class="text-center text-muted">Nenhuma coleta finalizada no período.</td></tr>';
                } else {
                    $temDados = true;
                    foreach (RelatorioService::resumoGerador($result['rows']) as $row) {
                        $linhasResumo .= self::linha($row, false);
                    }
                    $linhasResumo .= self::linhaTotal($result, false);
                    foreach ($result['rows'] as $row) {
                        $linhas .= self::linha($row, true);
                    }
                    $linhas .= self::linhaTotal($result, true);
                }
            }
        }

        $qs = http_build_query([
            'modo' => $filtros['modo'],
            'competencia' => $filtros['competencia'],
            'competencia_ini' => $filtros['competencia_ini'],
            'competencia_fim' => $filtros['competencia_fim'],
            'ano' => $filtros['ano'],
            'tipo_residuo_id' => $tipoId,
        ]);

        $content = View::render('gerador/relatorio/index', [
            'tipos_options' => self::opcoesTipos($tipoId),
            'modo' => $filtros['modo'],
            'competencia' => CrudHelper::e($filtros['competencia']),
            'competencia_ini' => CrudHelper::e($filtros['competencia_ini']),
            'competencia_fim' => CrudHelper::e($filtros['competencia_fim']),
            'ano' => CrudHelper::e($filtros['ano']),
            'aviso' => $aviso !== '' ? '<div class="alert alert-warning">'.CrudHelper::e($aviso).'</div>' : '',
            'cabecalho' => $cabecalho !== '' ? '<p class="mb-3"><strong>'.CrudHelper::e($cabecalho).'</strong></p>' : '',
            'linhas_resumo' => $linhasResumo,
            'linhas' => $linhas,
            'mostrar_tabela' => $linhas !== '' ? '' : 'd-none',
            'mostrar_download' => $temDados ? '' : 'd-none',
            'csv_url' => CrudHelper::e(URL.'/gerador/relatorio/csv?'.$qs),
            'pdf_url' => CrudHelper::e(URL.'/gerador/relatorio/pdf?'.$qs),
        ]);

        return self::render('Relatório', $content, 'relatorio');
    }

    public static function csv($request): Response
    {
        $pacote = self::pacote($request);
        if ($pacote instanceof Response) {
            return $pacote;
        }

        $csv = "\xEF\xBB\xBF".RelatorioService::csvDetalheGerador($pacote['result']);
        $response = new Response(200, $csv, 'text/csv; charset=UTF-8');
        $response->addHeader('Content-Disposition', 'attachment; filename="relatorio-residuos-'.date('Y-m-d').'.csv"');
        $response->addHeader('Cache-Control', 'private, no-store');

        return $response;
    }

    public static function pdf($request): Response
    {
        $pacote = self::pacote($request);
        if ($pacote instanceof Response) {
            return $pacote;
        }

        $bytes = RelatorioGeradorPdfService::renderPdfBytes([
            'empresa' => CompanyConfig::name(GeradorScope::getOperadoraId()),
            'cliente' => self::nomeCliente(),
            'periodo' => date('d/m/Y', strtotime($pacote['result']['inicio'])).' a '.date('d/m/Y', strtotime($pacote['result']['fim'])),
            'residuo' => $pacote['residuo'],
            'result' => $pacote['result'],
        ]);
        $response = new Response(200, $bytes, 'application/pdf');
        $response->addHeader('Content-Disposition', 'attachment; filename="relatorio-residuos-'.date('Y-m-d').'.pdf"');
        $response->addHeader('Content-Length', (string)strlen($bytes));
        $response->addHeader('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @return array{result:array<string,mixed>,residuo:string}|Response */
    private static function pacote($request): array|Response
    {
        $filtros = self::filtros($request->getQueryParams());
        $tipoId = (int)$filtros['tipo_residuo_id'];
        $tipo = $tipoId > 0 ? EntityTipoResiduo::getById($tipoId) : null;
        if ($tipoId > 0 && !$tipo) {
            return new Response(400, 'Tipo de resíduo não encontrado.');
        }
        $result = self::consultar($filtros);
        if (!$result['ok']) {
            return new Response(400, $result['message']);
        }
        if ($result['rows'] === []) {
            return new Response(400, 'Nenhuma coleta finalizada no período.');
        }

        return [
            'result' => $result,
            'residuo' => $tipo ? $tipo->nome : 'Todos',
        ];
    }

    /** @param array<string, mixed> $filtros */
    private static function consultar(array $filtros): array
    {
        return RelatorioService::detalheGerador(
            GeradorScope::getClienteId(),
            GeradorScope::getOperadoraId(),
            $filtros
        );
    }

    private static function nomeCliente(): string
    {
        $session = GeradorSession::getData() ?? [];

        return (string)($session['cliente_nome'] ?? 'Cliente');
    }

    /** @param array<string, mixed> $row */
    private static function linha(array $row, bool $comMes): string
    {
        $kg = (float)$row['kg'];
        $mes = $comMes
            ? '<td>'.RelatorioService::mesExibicao((string)$row['competencia']).'</td>'
            : '';

        return '<tr>'
            .$mes
            .'<td>'.CrudHelper::e((string)$row['tipo_nome']).'</td>'
            .'<td>'.CrudHelper::e(RelatorioService::classificacaoExibicao((string)($row['classe_nome'] ?? ''), (string)($row['grupo_codigo'] ?? ''))).'</td>'
            .'<td class="text-end">'.(int)$row['coletas'].'</td>'
            .'<td class="text-end">'.number_format($kg, 3, ',', '.').'</td>'
            .'<td class="text-end">'.number_format($kg / 1000, 3, ',', '.').'</td>'
            .'</tr>';
    }

    /** @param array<string, mixed> $result */
    private static function linhaTotal(array $result, bool $comMes): string
    {
        $kg = (float)$result['total_kg'];
        $span = $comMes ? 3 : 2;

        return '<tr class="fw-bold">
            <td colspan="'.$span.'">Total</td>
            <td class="text-end">'.(int)$result['total_coletas'].'</td>
            <td class="text-end">'.number_format($kg, 3, ',', '.').'</td>
            <td class="text-end">'.number_format($kg / 1000, 3, ',', '.').'</td>
        </tr>';
    }

    /** @param array<string, mixed> $input */
    private static function filtros(array $input): array
    {
        $modo = (string)($input['modo'] ?? 'mes');
        if (!in_array($modo, ['mes', 'intervalo', 'ano'], true)) {
            $modo = 'mes';
        }
        $mesAtual = date('Y-m');
        $competencia = trim((string)($input['competencia'] ?? ''));
        $inicio = trim((string)($input['competencia_ini'] ?? ''));
        $fim = trim((string)($input['competencia_fim'] ?? ''));
        $ano = trim((string)($input['ano'] ?? ''));

        return [
            'modo' => $modo,
            'competencia' => $competencia !== '' ? $competencia : $mesAtual,
            'competencia_ini' => $inicio !== '' ? $inicio : $mesAtual,
            'competencia_fim' => $fim !== '' ? $fim : $mesAtual,
            'ano' => $ano !== '' ? $ano : date('Y'),
            'tipo_residuo_id' => (int)($input['tipo_residuo_id'] ?? 0),
        ];
    }

    private static function opcoesTipos(int $selecionado): string
    {
        $html = '<option value="0"'.($selecionado === 0 ? ' selected' : '').'>Todos</option>';
        foreach (EntityTipoResiduo::list('t.ativo = 1', [], '500') as $tipo) {
            $sel = $tipo->id === $selecionado ? ' selected' : '';
            $html .= '<option value="'.$tipo->id.'"'.$sel.'>'.CrudHelper::e($tipo->nome).'</option>';
        }

        return $html;
    }
}
