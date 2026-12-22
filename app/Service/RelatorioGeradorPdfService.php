<?php

namespace App\Service;

use App\Common\Helpers\CrudHelper;
use Dompdf\Dompdf;
use Dompdf\Options;

class RelatorioGeradorPdfService
{
    /**
     * @param array{cliente:string,empresa:string,periodo:string,residuo:string,result:array<string,mixed>} $dados
     */
    public static function renderPdfBytes(array $dados): string
    {
        $result = $dados['result'];
        $resumo = RelatorioService::resumoGerador($result['rows']);
        $html = self::html($dados, $resumo, $result);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * @param array{cliente:string,empresa:string,periodo:string,residuo:string} $dados
     * @param array<int, array<string, mixed>> $resumo
     * @param array<string, mixed> $result
     */
    private static function html(array $dados, array $resumo, array $result): string
    {
        $totalKg = (float)$result['total_kg'];
        $linhasResumo = self::linhas($resumo, false);
        $linhasMes = self::linhas($result['rows'], true);
        if ($linhasResumo === '') {
            $linhasResumo = '<tr><td colspan="5">Nenhuma coleta finalizada no período.</td></tr>';
            $linhasMes = '<tr><td colspan="6">Nenhuma coleta finalizada no período.</td></tr>';
        }

        return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><style>
            body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
            h1 { font-size: 16px; margin: 0 0 4px; }
            h2 { font-size: 13px; margin: 16px 0 6px; }
            p { margin: 0 0 4px; }
            table { width: 100%; border-collapse: collapse; }
            th, td { border: 1px solid #ccc; padding: 4px 6px; }
            th { background: #f2f2f2; text-align: left; }
            .num { text-align: right; }
            .total td { font-weight: bold; }
        </style></head><body>
            <h1>'.CrudHelper::e($dados['empresa']).'</h1>
            <p>Relatório de resíduos — '.CrudHelper::e($dados['cliente']).'</p>
            <p>Período: '.CrudHelper::e($dados['periodo']).' · Resíduo: '.CrudHelper::e($dados['residuo']).'</p>
            <p>Total: '.CrudHelper::e(self::kg($totalKg)).' · '.CrudHelper::e(self::ton($totalKg)).' · '.(int)$result['total_coletas'].' coleta(s)</p>
            <h2>Resumo por resíduo</h2>
            <table>
                <thead><tr><th>Resíduo</th><th>Classificação</th><th class="num">Coletas</th><th class="num">Kg</th><th class="num">Toneladas</th></tr></thead>
                <tbody>'.$linhasResumo.self::totalRow($result, false).'</tbody>
            </table>
            <h2>Detalhe por mês</h2>
            <table>
                <thead><tr><th>Mês</th><th>Resíduo</th><th>Classificação</th><th class="num">Coletas</th><th class="num">Kg</th><th class="num">Toneladas</th></tr></thead>
                <tbody>'.$linhasMes.self::totalRow($result, true).'</tbody>
            </table>
        </body></html>';
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function linhas(array $rows, bool $comMes): string
    {
        $html = '';
        foreach ($rows as $row) {
            $kg = (float)$row['kg'];
            $html .= '<tr>';
            if ($comMes) {
                $html .= '<td>'.CrudHelper::e(RelatorioService::mesExibicao((string)$row['competencia'])).'</td>';
            }
            $html .= '<td>'.CrudHelper::e((string)$row['tipo_nome']).'</td>'
                .'<td>'.CrudHelper::e(RelatorioService::classificacaoExibicao((string)($row['classe_nome'] ?? ''), (string)($row['grupo_codigo'] ?? ''))).'</td>'
                .'<td class="num">'.(int)$row['coletas'].'</td>'
                .'<td class="num">'.CrudHelper::e(self::kg($kg)).'</td>'
                .'<td class="num">'.CrudHelper::e(self::ton($kg)).'</td>'
                .'</tr>';
        }

        return $html;
    }

    /** @param array<string, mixed> $result */
    private static function totalRow(array $result, bool $comMes): string
    {
        if (($result['rows'] ?? []) === []) {
            return '';
        }
        $kg = (float)$result['total_kg'];
        $span = $comMes ? 3 : 2;

        return '<tr class="total"><td colspan="'.$span.'">Total</td>'
            .'<td class="num">'.(int)$result['total_coletas'].'</td>'
            .'<td class="num">'.CrudHelper::e(self::kg($kg)).'</td>'
            .'<td class="num">'.CrudHelper::e(self::ton($kg)).'</td></tr>';
    }

    private static function kg(float $kg): string
    {
        return number_format($kg, 3, ',', '.');
    }

    private static function ton(float $kg): string
    {
        return number_format($kg / 1000, 3, ',', '.');
    }
}
