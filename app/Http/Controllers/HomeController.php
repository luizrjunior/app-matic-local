<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

use Illuminate\Http\Response;

use Alves\Escpos\PrintConnectors\WindowsPrintConnector;
use Alves\Escpos\CapabilityProfile;
use Alves\Escpos\Printer;
use Alves\Escpos\EscposImage;
use Alves\Escpos\ImagickEscposImage;

use Illuminate\Support\Facades\Http;

class HomeController extends Controller
{
    const MESSAGE_INSERT_SUCCESS = "Cupom Não Fiscal Impresso com Sucesso!";

    public function index()
    {
        $nomeImpressora = Cookie::get('nomeImpressora');
        $nomeComputador = Cookie::get('nomeComputador');
        $pessoaPaiId = Cookie::get('pessoaPaiId');

        if (Cookie::has('nomeImpressora')) {
            $nomeImpressora = Cookie::get('nomeImpressora');
        }
        if (Cookie::has('nomeComputador')) {
            $nomeComputador = Cookie::get('nomeComputador');
        }
        if (Cookie::has('pessoaPaiId')) {
            $pessoaPaiId = Cookie::get('pessoaPaiId');
        }

        return view('welcome', compact('nomeImpressora', 'nomeComputador', 'pessoaPaiId'));
    }

    public function salvar(Request $request)
    {
        Cookie::queue('nomeImpressora', $request->nomeImpressora, 129600);
        Cookie::queue('nomeComputador', $request->nomeComputador, 129600);
        Cookie::queue('pessoaPaiId', $request->pessoaPaiId, 129600);

        return redirect('/');
    }

    public function imprimir(Request $request)
    {
        $dados = json_decode($request->dadosImpressao, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return response()->json([
                'message' => 'JSON inválido: ' . json_last_error_msg(),
            ], 422);
        }

        // Atalho: tudo que interessa está em $dados['impressao']
        $impressao = $dados['impressao'] ?? [];
        $venda = $impressao['venda'] ?? [];
        $pessoa = $venda['pessoa_pai'] ?? [];
        $criador = $venda['criador'] ?? [];

        if (empty($venda)) {
            return response()->json(['message' => 'Dados da venda ausentes.'], 422);
        }

        /* ---------------------------------------------------------------
         | 1. Empresa
         * --------------------------------------------------------------- */
        $empresa = $pessoa['nome_fantasia'] ?? '';
        if ($empresa === '' || $empresa === null) {
            $empresa = $pessoa['nome'] ?? '';
        }

        /* ---------------------------------------------------------------
         | 1. Atendente
         * --------------------------------------------------------------- */
        $atendente = $criador['nome_fantasia'] ?? '';
        if ($atendente === '' || $atendente === null) {
            $atendente = $criador['nome'] ?? '';
        }

        /* ---------------------------------------------------------------
         | 2. Endereço (montagem enxuta)
         * --------------------------------------------------------------- */
        $partes = [];

        if (!empty($pessoa['logradouro'])) {
            $partes[] = $pessoa['logradouro'];
        }
        if (!empty($pessoa['numero'])) {
            $partes[] = 'Nº ' . $pessoa['numero'];
        }
        if (!empty($pessoa['bairro'])) {
            $partes[] = 'Bairro ' . $pessoa['bairro'];
        }

        if (!empty($pessoa['cidade_id']) && !empty($pessoa['cidade']['nome'])) {
            $cidade = $pessoa['cidade']['nome'];
            if (!empty($pessoa['cidade']['uf'])) {
                $cidade .= '/' . $pessoa['cidade']['uf'];
            }
            $partes[] = 'Cidade ' . $cidade;
        } elseif (!empty($pessoa['uf'])) {
            $partes[] = $pessoa['uf'];
        }

        if (!empty($pessoa['cep'])) {
            $partes[] = 'CEP ' . $pessoa['cep'];
        }

        $endereco = implode(' - ', $partes);

        $telefone = $pessoa['telefone'] ?? '';

        /* ---------------------------------------------------------------
         | 3. Documento
         * --------------------------------------------------------------- */
        if (!empty($pessoa['cnpj'])) {
            $documentoIdentificador = 'CNPJ: ' . $pessoa['cnpj'];
        } elseif (!empty($pessoa['cpf'])) {
            $documentoIdentificador = 'CPF: ' . $pessoa['cpf'];
        } else {
            $documentoIdentificador = '';
        }

        /* ---------------------------------------------------------------
         | 4. Logo
         * --------------------------------------------------------------- */
        $urlPictureLogo = $pessoa['urlPictureLogo'];

        /* ---------------------------------------------------------------
         | 5. Itens e totais (antes de imprimir, para checar erros)
         * --------------------------------------------------------------- */
        $itens = $venda['itens'] ?? [];

        $total = 0.0;
        $linhasItens = [];

        foreach ($itens as $item) {
            $descricao = $item['produto']['descricao'] ?? '';
            $quantidade = (float)($item['quantidade'] ?? 0);
            $valor = (float)($item['valor'] ?? 0);
            $desconto = (float)($item['desconto'] ?? 0);

            $valorUnitario = $desconto > 0
                ? $valor - ($valor * ($desconto / 100))
                : $valor;

            $totalLinha = $valorUnitario * $quantidade;
            $total += $totalLinha;

            $produto = str_pad(substr(mb_strtoupper($descricao), 0, 22), 22, ' ', STR_PAD_RIGHT);

            $linhasItens[] = sprintf(
                '%s %s (%s) --> %s',
                number_format($quantidade, 3, '.', ''),
                $produto,
                number_format($valor, 2, ',', '.'),
                number_format($totalLinha, 2, ',', '.')
            );
        }

        $total_geral = number_format($total, 2, ',', '.');

        /* ---------------------------------------------------------------
         | 6. Impressão
         * --------------------------------------------------------------- */
        try {
            $connector = new WindowsPrintConnector('smb://' . Cookie::get('nomeComputador') . '/' . Cookie::get('nomeImpressora'));
            $printer = new Printer($connector);

            try {
                $tux = EscposImage::load($urlPictureLogo, false);
                $printer->setJustification(Printer::JUSTIFY_CENTER);
                $printer->bitImage($tux);
            } catch (\Throwable $e) {
                // Não impede a impressão do extrato se a logo falhar
                \Log::warning('Falha ao carregar logo da impressora: ' . $e->getMessage());
            }

            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 2);
            $printer->text($empresa);
            $printer->feed(1);

            $printer->setTextSize(1, 1);
            $printer->text(" \n");
            $printer->text($endereco);
            $printer->text(" \n");
            $printer->text($telefone);
            $printer->text(" \n");
            $printer->text($documentoIdentificador);
            $printer->text(" \n");
            $printer->text(str_repeat('-', 48));

            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 2);
            $printer->feed(2);

            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 1);
            $printer->text(date('d/m/Y H:i:s', strtotime($venda['updated_at'])));
            $printer->feed(1);
            $printer->text('EXTRATO PARA SIMPLES CONFERÊNCIA');
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);
            $printer->text('QTDE/PRODUTO               PREÇO UN        TOTAL');
            $printer->feed(1);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);

            foreach ($linhasItens as $linha) {
                $printer->setJustification(Printer::JUSTIFY_LEFT);
                $printer->selectPrintMode(Printer::MODE_FONT_A);
                $printer->text($linha);
                $printer->feed(1);
            }

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setTextSize(2, 1);
            $printer->text("TOTAL R$.: {$total_geral}");
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text("ATENDENTE:  {$atendente}");
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setTextSize(2, 1);
            $printer->text('Agradecemos a preferência!');
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);
            $printer->text(str_repeat('-', 48));
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->selectPrintMode(Printer::MODE_FONT_B);
            $printer->setTextSize(2, 1);
            $printer->text('****DOCUMENTO NÃO FISCAL****');
            $printer->feed(2);

            $printer->cut();


        } finally {
            if (isset($printer)) {
                $printer->close();
            }
        }

        return redirect('/finalizar/' . $impressao['id'])
            ->with('success', self::MESSAGE_INSERT_SUCCESS);
    }

    public function finalizar($impressao_id)
    {
        return view('finish', compact('impressao_id'));
    }
}
