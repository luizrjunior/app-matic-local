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
        dd(env('API_APP_MATIC_APP_URL'));

        Cookie::queue('nomeImpressora', $request->nomeImpressora, 129600);
        Cookie::queue('nomeComputador', $request->nomeComputador, 129600);
        Cookie::queue('pessoaPaiId', $request->pessoaPaiId, 129600);

        return redirect('/');
    }

    public function buscar()
    {
        $response = Http::post(env('API_APP_MATIC_APP_URL') . '/app-tarefas/impressao-pendente', [
            'pessoa_pai_id' => Cookie::get('pessoaPaiId')
        ]);

        dd($response->successful());

        if ($response->successful()) {
            $json = $response->json();
            $impressao = $json->impressao;
            $venda = $json->impressao->venda;

            $this->imprimir($venda, $impressao);
        }

        return redirect('/');
    }

    public function imprimir($venda, $impressao)
    {
        $atendente = $venda->criador->nome;
        if ($venda->criador->nome_fantasia != "") {
            $atendente = $venda->criador->nome_fantasia;
        }

        $endereco = "";
        if (!empty($venda->pessoa_pai->logradouro)) {
            $endereco .= $venda->pessoa_pai->logradouro;
        }
        if (!empty($venda->pessoa_pai->numero)) {
            $endereco .= " Nº " . $venda->pessoa_pai->numero;
        }
        if (!empty($venda->pessoa_pai->bairro)) {
            $endereco .= " - Bairro " . $venda->pessoa_pai->bairro;
        }
        if (!empty($venda->pessoa_pai->cidade_id)) {
            $endereco .= " - Cidade " . $venda->pessoa_pai->cidade->nome;
            $endereco .= "/" . $venda->pessoa_pai->cidade->uf;
        } else {
            if (!empty($venda->pessoa_pai->uf)) {
                $endereco .= " - " . $venda->pessoa_pai->uf;
            }
        }
        if (!empty($venda->pessoa_pai->cep)) {
            $endereco .= " - CEP " . $venda->pessoa_pai->cep;
        }
        $telefone = $venda->pessoa_pai->telefone;
        $documentoIdentificador = "CPF: " . $venda->pessoa_pai->cpf;
        if (!empty($venda->pessoa_pai->cnpj)) {
            $documentoIdentificador = "CNPJ: " . $venda->pessoa_pai->cnpj;
        }
        $urlPictureLogo = retornaUrlImagem(2, $venda->pessoa_pai_id);

        $connector = new WindowsPrintConnector('smb://luizrjunior/TM-T20');
        $printer = new Printer($connector);
        $tux = EscposImage::load($urlPictureLogo, false);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->bitImage($tux);
        $printer->setTextSize(1, 1);
        $printer->text(" \n");
        $printer->text($endereco);
        $printer->text(" \n");
        $printer->text($telefone);
        $printer->text(" \n");
        $printer->text($documentoIdentificador);
        $printer->text(" \n");
        $printer->text("------------------------------------------------");
        $printer->selectPrintMode(Printer::MODE_FONT_B);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setTextSize(2, 2);
        $printer->feed(2);

        $printer->selectPrintMode(Printer::MODE_FONT_B);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setTextSize(2, 1);
        $printer->text($venda->updated_at);
        $printer->feed(1);
        $printer->text('EXTRATO PARA SIMPLES CONFERÊNCIA');
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);
        $printer->text('QTDE/PRODUTO               PREÇO UN        TOTAL');
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);

        $items = !empty($venda->itens) ? $venda->itens : [];

        $total = 0;

        foreach ($items as $item) {
            $letras = strlen(trim(substr($item->produto->descricao, 0, 22)));
            $espacos = 28 - $letras;
            $produto = str_pad(substr($item->produto->descricao, 0, 22), $espacos, " ");
            $qtde = number_format($item->quantidade, 3, '.', '');
            $preco = number_format($item->valor, 2, ',', '.');
            $total_un = number_format($item->valor * $item->quantidade, 2, ',', '.');
            $valorPuro = $item->valor;
            if ($item->desconto > 0) {
                $valorPuro = $item->valor - ($item->valor * ($item->desconto / 100));
                $total_un = number_format(($item->valor - ($item->valor * ($item->desconto / 100))) * $item->quantidade, 2, ',', '.');
            }

            $printer->setJustification(Printer::JUSTIFY_RIGHT);
            $printer->selectPrintMode(Printer::MODE_FONT_A);

            $printer->text("{$qtde} {$produto} ({$preco}) --> {$total_un}");
            $printer->feed(1);

            $total += ($valorPuro * $item->quantidade);
        }

        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);

        $sub_total = number_format($total, 2, ',', '.');

        $total_geral = $sub_total;

        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_B);
        $printer->setTextSize(2, 1);
        $printer->text("TOTAL R$.: {$total_geral}");
        $printer->feed(1);

        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);

        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("ATENDENTE:  {$atendente}");
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->selectPrintMode(Printer::MODE_FONT_B);
        $printer->setTextSize(2, 1);
        $printer->text("Agradecemos a preferência!");
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_RIGHT);
        $printer->selectPrintMode(Printer::MODE_FONT_A);
        $printer->text("------------------------------------------------");
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->selectPrintMode(Printer::MODE_FONT_B);
        $printer->setTextSize(2, 1);
        $printer->text("****DOCUMENTO NÃO FISCAL****");
        $printer->feed(2);
        $printer->cut();
        $printer->close();

        Http::post('https://plataforma.appmatic.com.br/app-vendas/impressao-finalizada', [
            'impressao_id' => $impressao->impressao_id
        ]);

    }
}
