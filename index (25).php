
<?php
session_start();

/* =========================================================
   CONFIGURAÇÃO E BANCO DE DADOS
========================================================= */

define('DB_FILE', __DIR__ . '/dados.json');
define('COMISSAO', 0.03);

if (!file_exists(DB_FILE)) {
    $initial = array(
        'usuarios' => array(),
        'produtos' => array(),
        'vendas' => array(),
        'movimentacoes' => array()
    );

    file_put_contents(
        DB_FILE,
        json_encode($initial, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

function lerBanco() {
    $conteudo = @file_get_contents(DB_FILE);
    $dados = json_decode($conteudo, true);

    if (!is_array($dados)) {
        $dados = array();
    }

    $padrao = array(
        'usuarios' => array(),
        'produtos' => array(),
        'vendas' => array(),
        'movimentacoes' => array()
    );

    foreach ($padrao as $chave => $valor) {
        if (!isset($dados[$chave]) || !is_array($dados[$chave])) {
            $dados[$chave] = $valor;
        }
    }

    return $dados;
}

function salvarBanco($dados) {
    $json = json_encode(
        $dados,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
    );

    if ($json === false) {
        return false;
    }

    return file_put_contents(DB_FILE, $json, LOCK_EX) !== false;
}

function resposta($dados, $codigo = 200) {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

function usuarioAtual() {
    return isset($_SESSION['usuario']) ? $_SESSION['usuario'] : null;
}

function exigirLogin() {
    if (!usuarioAtual()) {
        resposta(array('ok' => false, 'erro' => 'Faça login novamente.'), 401);
    }
}

function exigirAdmin() {
    exigirLogin();

    if ($_SESSION['usuario']['tipo'] !== 'admin') {
        resposta(array('ok' => false, 'erro' => 'Acesso não autorizado.'), 403);
    }
}

function gerarId() {
    return bin2hex(random_bytes(8));
}

function dinheiro($valor) {
    return number_format((float)$valor, 2, ',', '.');
}

function dataAtual() {
    return date('Y-m-d H:i:s');
}

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* =========================================================
   API
========================================================= */

if (isset($_GET['api'])) {

    $acao = isset($_GET['acao']) ? $_GET['acao'] : '';
    $dados = lerBanco();

    $entrada = json_decode(file_get_contents('php://input'), true);

    if (!is_array($entrada)) {
        $entrada = array();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            ? $_SERVER['HTTP_X_CSRF_TOKEN']
            : '';

        if (!hash_equals($_SESSION['csrf'], $token)) {
            resposta(array('ok' => false, 'erro' => 'Sessão inválida. Atualize a página.'), 403);
        }
    }

    /* VERIFICAR PRIMEIRO ACESSO */

    if ($acao === 'status') {
        $adminExiste = false;

        foreach ($dados['usuarios'] as $u) {
            if ($u['tipo'] === 'admin') {
                $adminExiste = true;
                break;
            }
        }

        resposta(array(
            'ok' => true,
            'configurado' => $adminExiste,
            'usuario' => usuarioAtual()
        ));
    }

    /* CRIAR PRIMEIRO ADMINISTRADOR */

    if ($acao === 'configurar' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        foreach ($dados['usuarios'] as $u) {
            if ($u['tipo'] === 'admin') {
                resposta(array('ok' => false, 'erro' => 'O administrador já foi criado.'));
            }
        }

        $nome = trim(isset($entrada['nome']) ? $entrada['nome'] : '');
        $usuario = trim(isset($entrada['usuario']) ? $entrada['usuario'] : '');
        $senha = isset($entrada['senha']) ? $entrada['senha'] : '';

        if ($nome === '' || $usuario === '' || strlen($senha) < 6) {
            resposta(array(
                'ok' => false,
                'erro' => 'Preencha todos os campos. A senha precisa ter pelo menos 6 caracteres.'
            ));
        }

        $dados['usuarios'][] = array(
            'id' => gerarId(),
            'nome' => $nome,
            'usuario' => $usuario,
            'senha' => password_hash($senha, PASSWORD_DEFAULT),
            'tipo' => 'admin',
            'ativo' => true,
            'criado_em' => dataAtual()
        );

        if (!salvarBanco($dados)) {
            resposta(array('ok' => false, 'erro' => 'Não foi possível salvar os dados.'));
        }

        resposta(array('ok' => true, 'mensagem' => 'Administrador criado com sucesso!'));
    }

    /* LOGIN */

    if ($acao === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        $usuario = trim(isset($entrada['usuario']) ? $entrada['usuario'] : '');
        $senha = isset($entrada['senha']) ? $entrada['senha'] : '';

        foreach ($dados['usuarios'] as $u) {

            if (
                strtolower($u['usuario']) === strtolower($usuario) &&
                !empty($u['ativo']) &&
                password_verify($senha, $u['senha'])
            ) {
                session_regenerate_id(true);

                $_SESSION['usuario'] = array(
                    'id' => $u['id'],
                    'nome' => $u['nome'],
                    'usuario' => $u['usuario'],
                    'tipo' => $u['tipo']
                );

                resposta(array('ok' => true, 'usuario' => $_SESSION['usuario']));
            }
        }

        resposta(array('ok' => false, 'erro' => 'Usuário ou senha incorretos.'));
    }

    /* LOGOUT */

    if ($acao === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION = array();
        session_destroy();
        resposta(array('ok' => true));
    }

    /* A PARTIR DAQUI PRECISA ESTAR LOGADO */

    exigirLogin();

    /* LISTAR PRODUTOS */

    if ($acao === 'produtos') {
        resposta(array('ok' => true, 'produtos' => $dados['produtos']));
    }

    /* CADASTRAR OU EDITAR PRODUTO */

    if ($acao === 'salvar_produto' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        exigirAdmin();

        $codigo = trim(isset($entrada['codigo']) ? $entrada['codigo'] : '');
        $nome = trim(isset($entrada['nome']) ? $entrada['nome'] : '');
        $fabricante = trim(isset($entrada['fabricante']) ? $entrada['fabricante'] : '');
        $origem = trim(isset($entrada['origem']) ? $entrada['origem'] : '');
        $preco = isset($entrada['preco']) ? (float)$entrada['preco'] : 0;
        $id = isset($entrada['id']) ? $entrada['id'] : '';

        if ($codigo === '' || $nome === '' || $preco <= 0) {
            resposta(array('ok' => false, 'erro' => 'Informe o código QR, nome e preço válido.'));
        }

        foreach ($dados['produtos'] as $p) {
            if ($p['codigo'] === $codigo && $p['id'] !== $id) {
                resposta(array('ok' => false, 'erro' => 'Este código QR já está vinculado a outro produto.'));
            }
        }

        $encontrado = false;

        foreach ($dados['produtos'] as &$p) {
            if ($id !== '' && $p['id'] === $id) {
                $p['codigo'] = $codigo;
                $p['nome'] = $nome;
                $p['fabricante'] = $fabricante;
                $p['origem'] = $origem;
                $p['preco'] = $preco;
                $encontrado = true;
                break;
            }
        }
        unset($p);

        if (!$encontrado) {
            $dados['produtos'][] = array(
                'id' => gerarId(),
                'codigo' => $codigo,
                'nome' => $nome,
                'fabricante' => $fabricante,
                'origem' => $origem,
                'preco' => $preco,
                'estoque' => 0,
                'criado_em' => dataAtual()
            );
        }

        salvarBanco($dados);
        resposta(array('ok' => true, 'mensagem' => 'Produto salvo com sucesso.'));
    }

    /* ENTRADA DE ESTOQUE */

    if ($acao === 'entrada_estoque' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        exigirAdmin();

        $codigo = trim(isset($entrada['codigo']) ? $entrada['codigo'] : '');
        $quantidade = isset($entrada['quantidade']) ? (int)$entrada['quantidade'] : 0;

        if ($quantidade <= 0) {
            resposta(array('ok' => false, 'erro' => 'Informe uma quantidade válida.'));
        }

        $encontrado = false;

        foreach ($dados['produtos'] as &$p) {
            if ($p['codigo'] === $codigo) {
                $p['estoque'] += $quantidade;
                $encontrado = true;

                $dados['movimentacoes'][] = array(
                    'id' => gerarId(),
                    'produto' => $p['nome'],
                    'codigo' => $codigo,
                    'tipo' => 'Entrada',
                    'quantidade' => $quantidade,
                    'usuario' => $_SESSION['usuario']['nome'],
                    'data' => dataAtual()
                );

                break;
            }
        }
        unset($p);

        if (!$encontrado) {
            resposta(array('ok' => false, 'erro' => 'Produto não encontrado. Confira o QR Code.'));
        }

        salvarBanco($dados);
        resposta(array('ok' => true, 'mensagem' => 'Estoque atualizado.'));
    }

    /* CADASTRAR VENDEDOR */

    if ($acao === 'salvar_vendedor' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        exigirAdmin();

        $nome = trim(isset($entrada['nome']) ? $entrada['nome'] : '');
        $usuario = trim(isset($entrada['usuario']) ? $entrada['usuario'] : '');
        $senha = isset($entrada['senha']) ? $entrada['senha'] : '';
        $id = isset($entrada['id']) ? $entrada['id'] : '';

        if ($nome === '' || $usuario === '') {
            resposta(array('ok' => false, 'erro' => 'Preencha nome e usuário.'));
        }

        if ($id === '' && strlen($senha) < 6) {
            resposta(array('ok' => false, 'erro' => 'A senha precisa ter pelo menos 6 caracteres.'));
        }

        foreach ($dados['usuarios'] as $u) {
            if (
                strtolower($u['usuario']) === strtolower($usuario) &&
                $u['id'] !== $id
            ) {
                resposta(array('ok' => false, 'erro' => 'Este usuário já está cadastrado.'));
            }
        }

        $encontrado = false;

        foreach ($dados['usuarios'] as &$u) {
            if ($id !== '' && $u['id'] === $id && $u['tipo'] === 'vendedor') {
                $u['nome'] = $nome;
                $u['usuario'] = $usuario;

                if ($senha !== '') {
                    $u['senha'] = password_hash($senha, PASSWORD_DEFAULT);
                }

                $encontrado = true;
                break;
            }
        }
        unset($u);

        if (!$encontrado) {
            $dados['usuarios'][] = array(
                'id' => gerarId(),
                'nome' => $nome,
                'usuario' => $usuario,
                'senha' => password_hash($senha, PASSWORD_DEFAULT),
                'tipo' => 'vendedor',
                'ativo' => true,
                'criado_em' => dataAtual()
            );
        }

        salvarBanco($dados);
        resposta(array('ok' => true, 'mensagem' => 'Vendedor salvo com sucesso.'));
    }

    /* LISTAR VENDEDORES */

    if ($acao === 'vendedores') {

        exigirAdmin();

        $lista = array();

        foreach ($dados['usuarios'] as $u) {
            if ($u['tipo'] === 'vendedor') {
                $lista[] = array(
                    'id' => $u['id'],
                    'nome' => $u['nome'],
                    'usuario' => $u['usuario'],
                    'ativo' => $u['ativo']
                );
            }
        }

        resposta(array('ok' => true, 'vendedores' => $lista));
    }

    /* ATIVAR / DESATIVAR VENDEDOR */

    if ($acao === 'status_vendedor' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        exigirAdmin();

        $id = isset($entrada['id']) ? $entrada['id'] : '';

        foreach ($dados['usuarios'] as &$u) {
            if ($u['id'] === $id && $u['tipo'] === 'vendedor') {
                $u['ativo'] = empty($u['ativo']);
                $novoStatus = $u['ativo'];
                unset($u);
                salvarBanco($dados);
                resposta(array('ok' => true, 'ativo' => $novoStatus));
            }
        }
        unset($u);

        resposta(array('ok' => false, 'erro' => 'Vendedor não encontrado.'));
    }

    /* REGISTRAR VENDA */

    if ($acao === 'vender' && $_SERVER['REQUEST_METHOD'] === 'POST') {

        $itensRecebidos = isset($entrada['itens']) ? $entrada['itens'] : array();

        if (!is_array($itensRecebidos) || count($itensRecebidos) === 0) {
            resposta(array('ok' => false, 'erro' => 'Adicione pelo menos um produto.'));
        }

        $itensVenda = array();
        $total = 0;

        foreach ($itensRecebidos as $item) {

            $codigo = isset($item['codigo']) ? trim($item['codigo']) : '';
            $quantidade = isset($item['quantidade']) ? (int)$item['quantidade'] : 0;

            if ($codigo === '' || $quantidade <= 0) {
                resposta(array('ok' => false, 'erro' => 'Produto ou quantidade inválida.'));
            }

            $produtoEncontrado = false;

            foreach ($dados['produtos'] as $p) {
                if ($p['codigo'] === $codigo) {

                    if ((int)$p['estoque'] < $quantidade) {
                        resposta(array(
                            'ok' => false,
                            'erro' => 'Estoque insuficiente para o produto: ' . $p['nome']
                        ));
                    }

                    $subtotal = (float)$p['preco'] * $quantidade;
                    $total += $subtotal;

                    $itensVenda[] = array(
                        'produto_id' => $p['id'],
                        'codigo' => $p['codigo'],
                        'nome' => $p['nome'],
                        'preco' => (float)$p['preco'],
                        'quantidade' => $quantidade,
                        'subtotal' => $subtotal
                    );

                    $produtoEncontrado = true;
                    break;
                }
            }

            if (!$produtoEncontrado) {
                resposta(array('ok' => false, 'erro' => 'Um dos produtos não foi encontrado.'));
            }
        }

        /* Baixa do estoque */

        foreach ($itensVenda as $item) {
            foreach ($dados['produtos'] as &$p) {
                if ($p['id'] === $item['produto_id']) {
                    $p['estoque'] -= $item['quantidade'];

                    $dados['movimentacoes'][] = array(
                        'id' => gerarId(),
                        'produto' => $p['nome'],
                        'codigo' => $p['codigo'],
                        'tipo' => 'Saída',
                        'quantidade' => $item['quantidade'],
                        'usuario' => $_SESSION['usuario']['nome'],
                        'data' => dataAtual()
                    );

                    break;
                }
            }
            unset($p);
        }

        $venda = array(
            'id' => gerarId(),
            'numero' => count($dados['vendas']) + 1,
            'vendedor_id' => $_SESSION['usuario']['id'],
            'vendedor' => $_SESSION['usuario']['nome'],
            'itens' => $itensVenda,
            'total' => $total,
            'comissao' => $_SESSION['usuario']['tipo'] === 'vendedor'
                ? $total * COMISSAO
                : 0,
            'data' => dataAtual()
        );

        $dados['vendas'][] = $venda;

        if (!salvarBanco($dados)) {
            resposta(array('ok' => false, 'erro' => 'Não foi possível salvar a venda.'));
        }

        resposta(array(
            'ok' => true,
            'mensagem' => 'Venda registrada com sucesso!',
            'venda' => $venda
        ));
    }

    /* DASHBOARD */

    if ($acao === 'dashboard') {

        $mesAtual = date('Y-m');
        $faturamento = 0;
        $vendasMes = 0;
        $comissao = 0;
        $minhasVendas = 0;

        foreach ($dados['vendas'] as $v) {

            $mesVenda = substr($v['data'], 0, 7);

            if ($mesVenda === $mesAtual) {

                if ($_SESSION['usuario']['tipo'] === 'admin' ||
                    $v['vendedor_id'] === $_SESSION['usuario']['id']) {

                    $minhasVendas += $v['total'];
                    $comissao += $v['total'] * COMISSAO;
                    $vendasMes++;
                }

                if ($_SESSION['usuario']['tipo'] === 'admin') {
                    $faturamento += $v['total'];
                }
            }
        }

        $estoqueTotal = 0;
        $produtosBaixo = 0;

        foreach ($dados['produtos'] as $p) {
            $estoqueTotal += (int)$p['estoque'];

            if ((int)$p['estoque'] <= 5) {
                $produtosBaixo++;
            }
        }

        resposta(array(
            'ok' => true,
            'faturamento' => $faturamento,
            'vendas_mes' => $vendasMes,
            'comissao' => $_SESSION['usuario']['tipo'] === 'vendedor'
                ? $comissao
                : 0,
            'minhas_vendas' => $minhasVendas,
            'estoque' => $estoqueTotal,
            'produtos_baixo' => $produtosBaixo,
            'total_produtos' => count($dados['produtos'])
        ));
    }

    /* HISTÓRICO DE VENDAS */

    if ($acao === 'historico') {

        $lista = array();

        foreach (array_reverse($dados['vendas']) as $v) {

            if (
                $_SESSION['usuario']['tipo'] === 'admin' ||
                $v['vendedor_id'] === $_SESSION['usuario']['id']
            ) {
                $lista[] = $v;
            }
        }

        resposta(array('ok' => true, 'vendas' => $lista));
    }

    /* MOVIMENTAÇÕES */

    if ($acao === 'movimentacoes') {

        exigirAdmin();

        resposta(array(
            'ok' => true,
            'movimentacoes' => array_reverse($dados['movimentacoes'])
        ));
    }

    resposta(array('ok' => false, 'erro' => 'Ação não encontrada.'), 404);
}

/* =========================================================
   INTERFACE
========================================================= */

$csrf = $_SESSION['csrf'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eletronic | Gestão de vendas</title>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"
        onerror="this.onerror=null;this.src='https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js';"></script>

<style>
:root {
    --bg:#f4f6fa;
    --surface:#ffffff;
    --text:#182230;
    --muted:#778397;
    --primary:#3157d5;
    --primary-dark:#2445b5;
    --border:#e8ecf2;
    --green:#169b69;
    --red:#dc5555;
    --shadow:0 8px 30px rgba(25,40,70,.06);
}

* {box-sizing:border-box}

body {
    margin:0;
    background:var(--bg);
    color:var(--text);
    font-family:Inter,Arial,sans-serif;
}

button,input,select {font:inherit}

button {
    border:0;
    cursor:pointer;
    transition:.2s;
}

button:disabled {opacity:.5;cursor:not-allowed}

.login-screen {
    min-height:100vh;
    display:flex;
    align-items:center;
    justify-content:center;
    padding:25px;
    background:linear-gradient(135deg,#edf1ff,#f8f9fc);
}

.login-card {
    width:100%;
    max-width:420px;
    padding:38px;
    background:white;
    border:1px solid var(--border);
    border-radius:22px;
    box-shadow:var(--shadow);
}

.logo {
    width:48px;
    height:48px;
    display:flex;
    align-items:center;
    justify-content:center;
    border-radius:14px;
    background:#e9edff;
    color:var(--primary);
    font-size:23px;
    font-weight:800;
    margin-bottom:24px;
}

h1 {font-size:25px;margin:0 0 9px}
h2 {font-size:19px;margin:0}
p {color:var(--muted);line-height:1.5}

.field {margin-top:18px}

.field label {
    display:block;
    font-size:13px;
    font-weight:650;
    margin-bottom:8px;
}

.field input,.field select {
    width:100%;
    padding:13px 14px;
    border:1px solid var(--border);
    border-radius:10px;
    outline:none;
    background:white;
}

.field input:focus,.field select:focus {
    border-color:var(--primary);
    box-shadow:0 0 0 3px rgba(49,87,213,.1);
}

.primary {
    background:var(--primary);
    color:white;
    padding:13px 18px;
    border-radius:10px;
    font-weight:700;
}

.primary:hover {background:var(--primary-dark)}

.full {width:100%;margin-top:22px}

.secondary {
    background:#eef1f7;
    color:#354258;
    padding:11px 15px;
    border-radius:9px;
    font-weight:650;
}

.danger {
    background:#fff0f0;
    color:var(--red);
    padding:9px 12px;
    border-radius:8px;
}

.app {display:none;min-height:100vh}

.sidebar {
    width:245px;
    background:#fff;
    border-right:1px solid var(--border);
    position:fixed;
    inset:0 auto 0 0;
    padding:25px 17px;
    display:flex;
    flex-direction:column;
    z-index:10;
}

.brand {
    display:flex;
    align-items:center;
    gap:12px;
    font-weight:800;
    font-size:18px;
    padding:0 10px 35px;
}

.brand .logo {
    width:38px;
    height:38px;
    font-size:18px;
    margin:0;
}

.nav-label {
    color:#a1aaba;
    font-size:10px;
    font-weight:800;
    letter-spacing:1.2px;
    padding:10px;
}

.nav button {
    width:100%;
    background:transparent;
    text-align:left;
    color:#667287;
    padding:13px 12px;
    border-radius:10px;
    margin:3px 0;
    font-size:13px;
    font-weight:650;
}

.nav button.active,.nav button:hover {
    background:#edf1ff;
    color:var(--primary);
}

.sidebar-bottom {margin-top:auto}

.user-box {
    border-top:1px solid var(--border);
    padding:18px 8px 0;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:8px;
}

.user-name {font-size:13px;font-weight:700}
.user-role {font-size:11px;color:var(--muted);margin-top:4px}

.main {
    margin-left:245px;
    padding:35px;
    max-width:1600px;
}

.topbar {
    display:flex;
    align-items:center;
    justify-content:space-between;
    margin-bottom:30px;
    gap:15px;
}

.page-title {font-size:25px;font-weight:800}
.page-subtitle {color:var(--muted);font-size:13px;margin-top:7px}

.content {display:none}
.content.active {display:block}

.cards {
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:16px;
    margin-bottom:25px;
}

.stat {
    background:white;
    border:1px solid var(--border);
    border-radius:15px;
    padding:21px;
    box-shadow:var(--shadow);
}

.stat-label {font-size:12px;color:var(--muted)}
.stat-value {font-size:25px;font-weight:800;margin-top:12px}
.stat-note {font-size:11px;color:var(--muted);margin-top:7px}

.panel {
    background:white;
    border:1px solid var(--border);
    border-radius:15px;
    padding:23px;
    margin-bottom:20px;
    box-shadow:var(--shadow);
}

.panel-head {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    margin-bottom:20px;
}

.grid-2 {
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:15px;
}

.form-grid {
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:0 15px;
}

.form-grid .wide {grid-column:1/-1}

.table-wrap {overflow-x:auto}

table {
    width:100%;
    border-collapse:collapse;
    font-size:13px;
    min-width:550px;
}

th {
    text-align:left;
    color:#8a95a6;
    font-size:11px;
    text-transform:uppercase;
    letter-spacing:.4px;
    padding:13px 10px;
    border-bottom:1px solid var(--border);
}

td {
    padding:15px 10px;
    border-bottom:1px solid #f0f2f6;
}

tr:last-child td {border-bottom:0}

.tag {
    display:inline-block;
    background:#edf1ff;
    color:var(--primary);
    padding:5px 9px;
    border-radius:20px;
    font-size:11px;
    font-weight:700;
}

.tag.green {background:#e7f8f0;color:var(--green)}
.tag.red {background:#fff0f0;color:var(--red)}

.actions {display:flex;gap:8px;flex-wrap:wrap}

.sale-layout {
    display:grid;
    grid-template-columns:1.2fr .8fr;
    gap:18px;
}

.product-result {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:10px;
    padding:14px 0;
    border-bottom:1px solid var(--border);
}

.product-result:last-child {border-bottom:0}

.product-name {font-weight:700;font-size:13px}
.product-info {font-size:11px;color:var(--muted);margin-top:5px}

.cart-item {
    display:flex;
    justify-content:space-between;
    gap:10px;
    padding:12px 0;
    border-bottom:1px solid var(--border);
    font-size:13px;
}

.cart-total {
    display:flex;
    justify-content:space-between;
    font-size:20px;
    font-weight:800;
    margin-top:20px;
}

.empty {
    padding:30px 10px;
    text-align:center;
    color:var(--muted);
    font-size:13px;
}

.notice {
    padding:13px 15px;
    border-radius:10px;
    background:#f0f4ff;
    color:#4259a5;
    font-size:12px;
    line-height:1.5;
    margin:15px 0;
}

#reader {
    width:100%;
    max-width:520px;
    min-height:220px;
    margin:15px auto;
}
.scanner-modal {
    display:none;
    position:fixed;
    inset:0;
    z-index:999;
    background:rgba(12,20,35,.72);
    padding:20px;
    align-items:center;
    justify-content:center;
}
.scanner-modal.open {display:flex}
.scanner-box {
    width:100%;
    max-width:580px;
    background:#fff;
    border-radius:18px;
    padding:22px;
    box-shadow:0 20px 70px rgba(0,0,0,.25);
    max-height:92vh;
    overflow:auto;
}
.scanner-head {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
}
.scanner-head h2 {font-size:18px}
.scanner-help {
    color:var(--muted);
    font-size:13px;
    line-height:1.5;
    margin:10px 0;
}
.scanner-actions {
    display:flex;
    justify-content:flex-end;
    margin-top:12px;
}
@media(max-width:520px) {
    .scanner-modal {padding:10px}
    .scanner-box {padding:16px;border-radius:14px}
}

.toast {
    position:fixed;
    bottom:25px;
    right:25px;
    background:#182230;
    color:white;
    padding:14px 20px;
    border-radius:10px;
    font-size:13px;
    z-index:100;
    box-shadow:var(--shadow);
    display:none;
}

.receipt {
    background:white;
    color:#111;
    max-width:420px;
    margin:auto;
    padding:25px;
    font-family:Arial,sans-serif;
}

.receipt h2 {text-align:center}
.receipt p {color:#333;font-size:12px;text-align:center}
.receipt table {min-width:0;font-size:12px}
.receipt th,.receipt td {padding:8px 3px;color:#111}
.receipt-total {text-align:right;font-weight:bold;margin-top:20px}

@media(max-width:1050px) {
    .cards {grid-template-columns:repeat(2,1fr)}
}

@media(max-width:760px) {
    .sidebar {
        width:100%;
        height:auto;
        position:relative;
        padding:12px;
    }

    .brand {padding:5px 8px 12px}
    .nav-label,.sidebar-bottom {display:none}

    .nav {
        display:flex;
        overflow-x:auto;
        gap:5px;
    }

    .nav button {
        white-space:nowrap;
        width:auto;
        padding:10px;
        font-size:12px;
    }

    .main {margin:0;padding:20px 14px}
    .cards {grid-template-columns:repeat(2,1fr);gap:10px}
    .stat {padding:15px}
    .stat-value {font-size:20px}
    .sale-layout,.grid-2 {grid-template-columns:1fr}
    .form-grid {grid-template-columns:1fr}
    .form-grid .wide {grid-column:auto}
    .topbar {align-items:flex-start}
    .page-title {font-size:21px}
}
</style>
</head>

<body>

<div id="loginScreen" class="login-screen">
    <div class="login-card">
        <div class="logo">E</div>

        <div id="setupBox" style="display:none">
            <h1>Vamos configurar?</h1>
            <p>Crie a conta de administrador para começar a utilizar o sistema.</p>

            <form id="setupForm">
                <div class="field">
                    <label>Nome completo</label>
                    <input name="nome" required placeholder="Seu nome">
                </div>

                <div class="field">
                    <label>Usuário</label>
                    <input name="usuario" required placeholder="Escolha um usuário">
                </div>

                <div class="field">
                    <label>Senha</label>
                    <input name="senha" type="password" required minlength="6" placeholder="Mínimo de 6 caracteres">
                </div>

                <div class="field">
                    <label>Confirmar senha</label>
                    <input name="confirmar" type="password" required minlength="6" placeholder="Digite novamente">
                </div>

                <button class="primary full">Criar administrador</button>
            </form>
        </div>

        <div id="loginBox" style="display:none">
            <h1>Bem-vindo de volta!</h1>
            <p>Acesse sua conta para continuar.</p>

            <form id="loginForm">
                <div class="field">
                    <label>Usuário</label>
                    <input name="usuario" required placeholder="Digite seu usuário">
                </div>

                <div class="field">
                    <label>Senha</label>
                    <input name="senha" type="password" required placeholder="Digite sua senha">
                </div>

                <button class="primary full">Entrar no sistema</button>
            </form>
        </div>
    </div>
</div>

<div id="app" class="app">

    <aside class="sidebar">
        <div class="brand">
            <div class="logo">E</div>
            <span>ELETRONIC</span>
        </div>

        <div class="nav-label">MENU PRINCIPAL</div>

        <nav class="nav">
            <button class="active" data-page="dashboard">▦ Visão geral</button>
            <button data-page="vendas">＋ Nova venda</button>
            <button data-page="historico">▤ Histórico</button>
            <button data-page="produtos" class="admin-only">□ Produtos</button>
            <button data-page="estoque" class="admin-only">↕ Estoque</button>
            <button data-page="vendedores" class="admin-only">♙ Vendedores</button>
            <button data-page="movimentacoes" class="admin-only">◷ Movimentações</button>
        </nav>

        <div class="sidebar-bottom">
            <div class="user-box">
                <div>
                    <div class="user-name" id="userName"></div>
                    <div class="user-role" id="userRole"></div>
                </div>
                <button class="danger" onclick="sair()">Sair</button>
            </div>
        </div>
    </aside>

    <main class="main">

        <div class="topbar">
            <div>
                <div class="page-title" id="pageTitle">Visão geral</div>
                <div class="page-subtitle" id="pageSubtitle">Acompanhe os resultados da loja.</div>
            </div>
            <div id="today"></div>
        </div>

        <!-- DASHBOARD -->

        <section class="content active" id="page-dashboard">
            <div class="cards">
                <div class="stat admin-only">
                    <div class="stat-label">Faturamento do mês</div>
                    <div class="stat-value" id="faturamento">R$ 0,00</div>
                    <div class="stat-note">Total de vendas da loja</div>
                </div>

                <div class="stat">
                    <div class="stat-label">Vendas no mês</div>
                    <div class="stat-value" id="vendasMes">0</div>
                    <div class="stat-note">Vendas realizadas</div>
                </div>

                <div class="stat">
                    <div class="stat-label" id="valorLabel">Total vendido</div>
                    <div class="stat-value" id="minhasVendas">R$ 0,00</div>
                    <div class="stat-note">Valor acumulado no mês</div>
                </div>

                <div class="stat" id="comissaoCard">
                    <div class="stat-label">Minha comissão</div>
                    <div class="stat-value" id="comissao">R$ 0,00</div>
                    <div class="stat-note">3% sobre as vendas do mês</div>
                </div>

                <div class="stat admin-only">
                    <div class="stat-label">Produtos cadastrados</div>
                    <div class="stat-value" id="totalProdutos">0</div>
                    <div class="stat-note">Itens no catálogo</div>
                </div>

                <div class="stat admin-only">
                    <div class="stat-label">Unidades em estoque</div>
                    <div class="stat-value" id="estoqueTotal">0</div>
                    <div class="stat-note">Quantidade disponível</div>
                </div>

                <div class="stat admin-only">
                    <div class="stat-label">Estoque baixo</div>
                    <div class="stat-value" id="estoqueBaixo">0</div>
                    <div class="stat-note">Produtos com 5 unidades ou menos</div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">
                    <h2>Bem-vindo ao painel</h2>
                </div>
                <p>Utilize o menu para registrar vendas, consultar seu histórico e acompanhar os resultados.</p>
                <button class="primary" onclick="abrirPagina('vendas')">Registrar uma venda</button>
            </div>
        </section>

        <!-- PRODUTOS -->

        <section class="content" id="page-produtos">
            <div class="panel">
                <div class="panel-head">
                    <h2 id="produtoFormTitle">Cadastrar produto</h2>
                </div>

                <form id="produtoForm">
                    <input type="hidden" name="id" id="produtoId">

                    <div class="form-grid">
                        <div class="field">
                            <label>Código do QR Code físico</label>
                            <div class="actions">
                                <input
                                    name="codigo"
                                    id="produtoCodigo"
                                    required
                                    placeholder="Digite ou leia o código"
                                    style="flex:1;min-width:180px"
                                >
                                <button
                                    type="button"
                                    class="secondary"
                                    onclick="iniciarLeitor('produtoCodigo')"
                                >
                                    Abrir câmera
                                </button>
                            </div>
                            <small style="display:block;color:#778397;margin-top:8px">
                                Você pode digitar o código manualmente ou escanear o QR Code físico.
                            </small>
                        </div>

                        <div class="field">
                            <label>Nome do produto</label>
                            <input name="nome" required placeholder="Ex.: Smartphone">
                        </div>

                        <div class="field">
                            <label>Fabricante</label>
                            <input name="fabricante" placeholder="Ex.: Samsung">
                        </div>

                        <div class="field">
                            <label>Origem</label>
                            <input name="origem" placeholder="Ex.: Brasil">
                        </div>

                        <div class="field">
                            <label>Preço de venda (R$)</label>
                            <input name="preco" type="number" min="0.01" step="0.01" required placeholder="0,00">
                        </div>
                    </div>

                    <div class="actions" style="margin-top:20px">
                        <button class="primary">Salvar produto</button>
                        <button type="button" class="secondary" onclick="limparProduto()">Limpar</button>
                    </div>
                </form>
            </div>

            <div class="panel">
                <div class="panel-head">
                    <h2>Produtos cadastrados</h2>
                    <button class="secondary" onclick="carregarProdutos()">Atualizar</button>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Produto</th>
                                <th>Código QR</th>
                                <th>Fabricante</th>
                                <th>Preço</th>
                                <th>Estoque</th>
                                <th>Ação</th>
                            </tr>
                        </thead>
                        <tbody id="tabelaProdutos"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ESTOQUE -->

        <section class="content" id="page-estoque">
            <div class="panel">
                <h2>Entrada de estoque</h2>
                <p>Leia o QR Code do produto ou digite o código para registrar a entrada.</p>

                <div class="field">
                    <label>Código do produto</label>
                    <div class="actions">
                        <input id="entradaCodigo" style="flex:1;min-width:180px" placeholder="Código QR">
                        <button class="secondary" onclick="iniciarLeitor('entradaCodigo')">Abrir câmera</button>
                    </div>
                </div>

                <div class="field">
                    <label>Quantidade recebida</label>
                    <input id="entradaQuantidade" type="number" min="1" value="1">
                </div>

                <button class="primary" style="margin-top:18px" onclick="registrarEntrada()">Confirmar entrada</button>
            </div>
        </section>

        <!-- VENDEDORES -->

        <section class="content" id="page-vendedores">
            <div class="panel">
                <h2 id="vendedorFormTitle">Cadastrar vendedor</h2>

                <form id="vendedorForm">
                    <input type="hidden" name="id" id="vendedorId">

                    <div class="form-grid">
                        <div class="field">
                            <label>Nome completo</label>
                            <input name="nome" required placeholder="Nome do vendedor">
                        </div>

                        <div class="field">
                            <label>Usuário de acesso</label>
                            <input name="usuario" required placeholder="Login do vendedor">
                        </div>

                        <div class="field wide">
                            <label>Senha <span id="senhaAjuda">(mínimo de 6 caracteres)</span></label>
                            <input name="senha" type="password" minlength="6" placeholder="Defina uma senha">
                        </div>
                    </div>

                    <button class="primary" style="margin-top:20px">Salvar vendedor</button>
                    <button type="button" class="secondary" onclick="limparVendedor()">Limpar</button>
                </form>
            </div>

            <div class="panel">
                <h2>Equipe de vendas</h2>
                <div class="table-wrap" style="margin-top:15px">
                    <table>
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>Usuário</th>
                                <th>Status</th>
                                <th>Ações</th>
                            </tr>
                        </thead>
                        <tbody id="tabelaVendedores"></tbody>
                    </table>
                </div>
                <div class="notice">A comissão dos vendedores é de 3% sobre o valor total dos produtos vendidos.</div>
            </div>
        </section>

        <!-- VENDAS -->

        <section class="content" id="page-vendas">
            <div class="sale-layout">

                <div class="panel">
                    <div class="panel-head">
                        <h2>Adicionar produtos</h2>
                    </div>

                    <div class="field">
                        <label>Buscar produto ou ler QR Code</label>
                        <div class="actions">
                            <input id="buscaProduto" style="flex:1;min-width:160px" placeholder="Nome ou código QR">
                            <button class="secondary" onclick="iniciarLeitor('buscaProduto')">Câmera</button>
                        </div>
                    </div>

                    <div id="resultadoBusca" style="margin-top:15px"></div>
                </div>

                <div class="panel">
                    <div class="panel-head">
                        <h2>Resumo da venda</h2>
                    </div>

                    <div id="carrinho">
                        <div class="empty">Nenhum produto adicionado.</div>
                    </div>

                    <div class="cart-total">
                        <span>Total</span>
                        <span id="totalCarrinho">R$ 0,00</span>
                    </div>

                    <button class="primary full" onclick="finalizarVenda()">Finalizar venda</button>
                    <button class="secondary full" onclick="limparCarrinho()">Limpar carrinho</button>
                </div>

            </div>
        </section>

        <!-- HISTÓRICO -->

        <section class="content" id="page-historico">
            <div class="panel">
                <div class="panel-head">
                    <h2>Histórico de vendas</h2>
                    <button class="secondary" onclick="carregarHistorico()">Atualizar</button>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Venda</th>
                                <th>Data</th>
                                <th>Vendedor</th>
                                <th>Itens</th>
                                <th>Total</th>
                                <th>Detalhes</th>
                            </tr>
                        </thead>
                        <tbody id="tabelaHistorico"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- MOVIMENTAÇÕES -->

        <section class="content" id="page-movimentacoes">
            <div class="panel">
                <div class="panel-head">
                    <h2>Movimentações de estoque</h2>
                    <button class="secondary" onclick="carregarMovimentacoes()">Atualizar</button>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Produto</th>
                                <th>Tipo</th>
                                <th>Quantidade</th>
                                <th>Responsável</th>
                            </tr>
                        </thead>
                        <tbody id="tabelaMovimentacoes"></tbody>
                    </table>
                </div>
            </div>
        </section>

    </main>
</div>

<div class="scanner-modal" id="scannerModal" aria-hidden="true">
    <div class="scanner-box">
        <div class="scanner-head">
            <h2>Leitor de QR Code</h2>
            <span class="tag green">Câmera ativa</span>
        </div>
        <p class="scanner-help">Aponte a câmera para o QR Code do produto. Mantenha o código dentro da área de leitura.</p>
        <div id="reader"></div>
        <div class="scanner-actions">
            <button type="button" class="secondary" onclick="pararLeitor()">Fechar câmera</button>
        </div>
    </div>
</div>

<div class="toast" id="toast"></div>

<script>
const CSRF = <?php echo json_encode($csrf); ?>;

let usuarioLogado = null;
let produtos = [];
let carrinho = [];
let leitorQR = null;
let destinoLeitor = '';

const titulos = {
    dashboard:['Visão geral','Acompanhe os resultados da loja.'],
    produtos:['Produtos','Gerencie o catálogo de produtos.'],
    estoque:['Estoque','Registre entradas de mercadorias.'],
    vendedores:['Vendedores','Gerencie os acessos da equipe.'],
    vendas:['Nova venda','Adicione produtos e finalize uma venda.'],
    historico:['Histórico','Consulte as vendas realizadas.'],
    movimentacoes:['Movimentações','Acompanhe entradas e saídas do estoque.']
};

function moeda(v) {
    return Number(v || 0).toLocaleString('pt-BR',{
        style:'currency',
        currency:'BRL'
    });
}

function escapar(v) {
    return String(v ?? '').replace(/[&<>"']/g, function(c) {
        return {
            '&':'&amp;',
            '<':'&lt;',
            '>':'&gt;',
            '"':'&quot;',
            "'":'&#039;'
        }[c];
    });
}

function mensagem(txt) {
    const t = document.getElementById('toast');
    t.textContent = txt;
    t.style.display = 'block';

    setTimeout(() => {
        t.style.display = 'none';
    }, 3200);
}

async function api(acao, dados = null) {
    const opcoes = {
        method:dados === null ? 'GET' : 'POST',
        headers:{'Content-Type':'application/json'}
    };

    if (dados !== null) {
        opcoes.headers['X-CSRF-Token'] = CSRF;
        opcoes.body = JSON.stringify(dados);
    }

    const resposta = await fetch('?api=1&acao=' + encodeURIComponent(acao), opcoes);
    const resultado = await resposta.json();

    if (!resposta.ok || !resultado.ok) {
        throw new Error(resultado.erro || 'Não foi possível concluir a operação.');
    }

    return resultado;
}

async function iniciar() {
    try {
        const r = await api('status');

        if (!r.configurado) {
            document.getElementById('setupBox').style.display = 'block';
            document.getElementById('loginBox').style.display = 'none';
            return;
        }

        if (r.usuario) {
            usuarioLogado = r.usuario;
            mostrarApp();
        } else {
            document.getElementById('setupBox').style.display = 'none';
            document.getElementById('loginBox').style.display = 'block';
        }
    } catch(e) {
        mensagem(e.message);
    }
}

document.getElementById('setupForm').addEventListener('submit', async function(e) {
    e.preventDefault();

    const f = new FormData(this);
    const senha = f.get('senha');
    const confirmar = f.get('confirmar');

    if (senha !== confirmar) {
        mensagem('As senhas não são iguais.');
        return;
    }

    try {
        await api('configurar',{
            nome:f.get('nome'),
            usuario:f.get('usuario'),
            senha:senha
        });

        mensagem('Administrador criado! Faça login.');
        this.reset();

        document.getElementById('setupBox').style.display = 'none';
        document.getElementById('loginBox').style.display = 'block';

    } catch(e) {
        mensagem(e.message);
    }
});

document.getElementById('loginForm').addEventListener('submit', async function(e) {
    e.preventDefault();

    const f = new FormData(this);

    try {
        const r = await api('login',{
            usuario:f.get('usuario'),
            senha:f.get('senha')
        });

        usuarioLogado = r.usuario;
        this.reset();
        mostrarApp();

    } catch(e) {
        mensagem(e.message);
    }
});

function mostrarApp() {
    document.getElementById('loginScreen').style.display = 'none';
    document.getElementById('app').style.display = 'block';

    document.getElementById('userName').textContent = usuarioLogado.nome;
    document.getElementById('userRole').textContent =
        usuarioLogado.tipo === 'admin' ? 'Administrador' : 'Vendedor';

    document.getElementById('today').textContent =
        new Date().toLocaleDateString('pt-BR');

    document.querySelectorAll('.admin-only').forEach(el => {
        el.style.display = usuarioLogado.tipo === 'admin' ? '' : 'none';
    });

    if (usuarioLogado.tipo === 'vendedor') {
        document.getElementById('valorLabel').textContent = 'Minhas vendas';
        document.getElementById('comissaoCard').style.display = '';
    } else {
        document.getElementById('comissaoCard').style.display = 'none';
    }

    abrirPagina('dashboard');
    carregarDashboard();
    carregarProdutos();
}

async function sair() {
    try {
        await api('logout',{});
        location.reload();
    } catch(e) {
        location.reload();
    }
}

document.querySelectorAll('.nav button').forEach(btn => {
    btn.addEventListener('click', () => abrirPagina(btn.dataset.page));
});

function abrirPagina(pagina) {
    if (usuarioLogado.tipo === 'vendedor' &&
        ['produtos','estoque','vendedores','movimentacoes'].includes(pagina)) {
        return;
    }

    if (leitorQR) {
        pararLeitor();
    }

    document.querySelectorAll('.content').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.nav button').forEach(el => el.classList.remove('active'));

    document.getElementById('page-' + pagina).classList.add('active');

    const botao = document.querySelector('[data-page="' + pagina + '"]');
    if (botao) botao.classList.add('active');

    document.getElementById('pageTitle').textContent = titulos[pagina][0];
    document.getElementById('pageSubtitle').textContent = titulos[pagina][1];

    if (pagina === 'dashboard') carregarDashboard();
    if (pagina === 'produtos') carregarProdutos();
    if (pagina === 'vendedores') carregarVendedores();
    if (pagina === 'historico') carregarHistorico();
    if (pagina === 'movimentacoes') carregarMovimentacoes();
    if (pagina === 'vendas') atualizarBusca();
}

/* DASHBOARD */

async function carregarDashboard() {
    try {
        const r = await api('dashboard');

        document.getElementById('faturamento').textContent = moeda(r.faturamento);
        document.getElementById('vendasMes').textContent = r.vendas_mes;
        document.getElementById('minhasVendas').textContent = moeda(r.minhas_vendas);
        document.getElementById('comissao').textContent = moeda(r.comissao);
        document.getElementById('totalProdutos').textContent = r.total_produtos;
        document.getElementById('estoqueTotal').textContent = r.estoque;
        document.getElementById('estoqueBaixo').textContent = r.produtos_baixo;

    } catch(e) {
        mensagem(e.message);
    }
}

/* PRODUTOS */

async function carregarProdutos() {
    try {
        const r = await api('produtos');
        produtos = r.produtos;

        const tbody = document.getElementById('tabelaProdutos');

        if (!produtos.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty">Nenhum produto cadastrado.</td></tr>';
            return;
        }

        tbody.innerHTML = produtos.map(p => `
            <tr>
                <td><strong>${escapar(p.nome)}</strong><br><small>${escapar(p.origem || '')}</small></td>
                <td>${escapar(p.codigo)}</td>
                <td>${escapar(p.fabricante || '-')}</td>
                <td>${moeda(p.preco)}</td>
                <td><span class="tag ${p.estoque <= 5 ? 'red' : 'green'}">${p.estoque} un.</span></td>
                <td><button class="secondary" onclick="editarProduto('${p.id}')">Editar</button></td>
            </tr>
        `).join('');

        atualizarBusca();

    } catch(e) {
        mensagem(e.message);
    }
}

document.getElementById('produtoForm').addEventListener('submit', async function(e) {
    e.preventDefault();

    const f = new FormData(this);

    try {
        await api('salvar_produto',{
            id:f.get('id'),
            codigo:f.get('codigo').trim(),
            nome:f.get('nome').trim(),
            fabricante:f.get('fabricante'),
            origem:f.get('origem'),
            preco:Number(f.get('preco'))
        });

        mensagem('Produto salvo com sucesso.');
        limparProduto();
        carregarProdutos();
        carregarDashboard();

    } catch(e) {
        mensagem(e.message);
    }
});

function editarProduto(id) {
    const p = produtos.find(x => x.id === id);
    if (!p) return;

    document.getElementById('produtoId').value = p.id;
    document.getElementById('produtoCodigo').value = p.codigo;

    const form = document.getElementById('produtoForm');
    form.elements['nome'].value = p.nome;
    form.elements['fabricante'].value = p.fabricante || '';
    form.elements['origem'].value = p.origem || '';
    form.elements['preco'].value = p.preco;

    document.getElementById('produtoFormTitle').textContent = 'Editar produto';
    form.scrollIntoView({behavior:'smooth'});
}

function limparProduto() {
    document.getElementById('produtoForm').reset();
    document.getElementById('produtoId').value = '';
    document.getElementById('produtoFormTitle').textContent = 'Cadastrar produto';
}

/* ESTOQUE */

async function registrarEntrada() {
    const codigo = document.getElementById('entradaCodigo').value.trim();
    const quantidade = Number(document.getElementById('entradaQuantidade').value);

    if (!codigo || quantidade <= 0) {
        mensagem('Informe o código e a quantidade.');
        return;
    }

    try {
        await api('entrada_estoque',{codigo,quantidade});
        mensagem('Entrada registrada com sucesso.');
        document.getElementById('entradaCodigo').value = '';
        document.getElementById('entradaQuantidade').value = 1;
        carregarProdutos();
        carregarDashboard();
    } catch(e) {
        mensagem(e.message);
    }
}

/* VENDEDORES */

async function carregarVendedores() {
    try {
        const r = await api('vendedores');
        const tbody = document.getElementById('tabelaVendedores');

        if (!r.vendedores.length) {
            tbody.innerHTML = '<tr><td colspan="4" class="empty">Nenhum vendedor cadastrado.</td></tr>';
            return;
        }

        tbody.innerHTML = r.vendedores.map(v => `
            <tr>
                <td><strong>${escapar(v.nome)}</strong></td>
                <td>${escapar(v.usuario)}</td>
                <td><span class="tag ${v.ativo ? 'green' : 'red'}">${v.ativo ? 'Ativo' : 'Inativo'}</span></td>
                <td class="actions">
                    <button class="secondary" onclick="editarVendedor('${v.id}','${escapar(v.nome)}','${escapar(v.usuario)}')">Editar</button>
                    <button class="secondary" onclick="alternarVendedor('${v.id}')">${v.ativo ? 'Desativar' : 'Ativar'}</button>
                </td>
            </tr>
        `).join('');

    } catch(e) {
        mensagem(e.message);
    }
}

document.getElementById('vendedorForm').addEventListener('submit', async function(e) {
    e.preventDefault();

    const f = new FormData(this);

    try {
        await api('salvar_vendedor',{
            id:f.get('id'),
            nome:f.get('nome').trim(),
            usuario:f.get('usuario').trim(),
            senha:f.get('senha')
        });

        mensagem('Vendedor salvo com sucesso.');
        limparVendedor();
        carregarVendedores();

    } catch(e) {
        mensagem(e.message);
    }
});

function editarVendedor(id,nome,usuario) {
    document.getElementById('vendedorId').value = id;
    const form = document.getElementById('vendedorForm');
    form.elements['nome'].value = nome;
    form.elements['usuario'].value = usuario;
    form.elements['senha'].value = '';
    document.getElementById('vendedorFormTitle').textContent = 'Editar vendedor';
    form.scrollIntoView({behavior:'smooth'});
}

function limparVendedor() {
    document.getElementById('vendedorForm').reset();
    document.getElementById('vendedorId').value = '';
    document.getElementById('vendedorFormTitle').textContent = 'Cadastrar vendedor';
}

async function alternarVendedor(id) {
    try {
        await api('status_vendedor',{id});
        mensagem('Status atualizado.');
        carregarVendedores();
    } catch(e) {
        mensagem(e.message);
    }
}

/* VENDAS E CARRINHO */

document.getElementById('buscaProduto').addEventListener('input', atualizarBusca);

function atualizarBusca() {
    const campo = document.getElementById('buscaProduto');
    if (!campo) return;

    const termo = campo.value.toLowerCase().trim();

    const encontrados = produtos.filter(p =>
        p.nome.toLowerCase().includes(termo) ||
        p.codigo.toLowerCase().includes(termo)
    );

    const div = document.getElementById('resultadoBusca');

    if (!encontrados.length) {
        div.innerHTML = '<div class="empty">Nenhum produto encontrado.</div>';
        return;
    }

    div.innerHTML = encontrados.map(p => `
        <div class="product-result">
            <div>
                <div class="product-name">${escapar(p.nome)}</div>
                <div class="product-info">${escapar(p.codigo)} · Estoque: ${p.estoque}</div>
                <div class="product-info">${moeda(p.preco)}</div>
            </div>
            <button class="primary" onclick="adicionarCarrinho('${p.codigo}')"
                ${p.estoque <= 0 ? 'disabled' : ''}>Adicionar</button>
        </div>
    `).join('');
}

function adicionarCarrinho(codigo) {
    const p = produtos.find(x => x.codigo === codigo);
    if (!p) return;

    const item = carrinho.find(x => x.codigo === codigo);
    const quantidadeAtual = item ? item.quantidade : 0;

    if (quantidadeAtual + 1 > p.estoque) {
        mensagem('Quantidade maior que o estoque disponível.');
        return;
    }

    if (item) {
        item.quantidade++;
    } else {
        carrinho.push({codigo,quantidade:1});
    }

    renderCarrinho();
}

function alterarQuantidade(codigo,delta) {
    const item = carrinho.find(x => x.codigo === codigo);
    const p = produtos.find(x => x.codigo === codigo);

    if (!item || !p) return;

    const nova = item.quantidade + delta;

    if (nova <= 0) {
        carrinho = carrinho.filter(x => x.codigo !== codigo);
    } else if (nova <= p.estoque) {
        item.quantidade = nova;
    } else {
        mensagem('Estoque insuficiente.');
    }

    renderCarrinho();
}

function removerCarrinho(codigo) {
    carrinho = carrinho.filter(x => x.codigo !== codigo);
    renderCarrinho();
}

function renderCarrinho() {
    const div = document.getElementById('carrinho');
    let total = 0;

    if (!carrinho.length) {
        div.innerHTML = '<div class="empty">Nenhum produto adicionado.</div>';
        document.getElementById('totalCarrinho').textContent = moeda(0);
        return;
    }

    div.innerHTML = carrinho.map(item => {
        const p = produtos.find(x => x.codigo === item.codigo);
        if (!p) return '';

        const subtotal = p.preco * item.quantidade;
        total += subtotal;

        return `
            <div class="cart-item">
                <div style="flex:1">
                    <strong>${escapar(p.nome)}</strong>
                    <div style="color:#778397;margin-top:5px">${moeda(p.preco)} cada</div>
                    <div class="actions" style="margin-top:8px">
                        <button class="secondary" onclick="alterarQuantidade('${item.codigo}',-1)">−</button>
                        <strong style="padding:8px">${item.quantidade}</strong>
                        <button class="secondary" onclick="alterarQuantidade('${item.codigo}',1)">+</button>
                        <button class="danger" onclick="removerCarrinho('${item.codigo}')">Remover</button>
                    </div>
                </div>
                <strong>${moeda(subtotal)}</strong>
            </div>
        `;
    }).join('');

    document.getElementById('totalCarrinho').textContent = moeda(total);
}

function limparCarrinho() {
    carrinho = [];
    renderCarrinho();
}

async function finalizarVenda() {
    if (!carrinho.length) {
        mensagem('Adicione produtos antes de finalizar.');
        return;
    }

    if (!confirm('Deseja confirmar esta venda?')) return;

    try {
        const r = await api('vender',{itens:carrinho});

        carrinho = [];
        renderCarrinho();

        mensagem('Venda registrada com sucesso!');
        carregarProdutos();
        carregarDashboard();
        carregarHistorico();

        mostrarCupom(r.venda);

    } catch(e) {
        mensagem(e.message);
    }
}

/* CUPOM NÃO FISCAL */

function mostrarCupom(venda) {
    const itens = venda.itens.map(i => `
        <tr>
            <td>${escapar(i.nome)} x${i.quantidade}</td>
            <td style="text-align:right">${moeda(i.subtotal)}</td>
        </tr>
    `).join('');

    const janela = window.open('', '_blank', 'width=480,height=700');

    if (!janela) {
        mensagem('Permita pop-ups para imprimir o cupom.');
        return;
    }

    janela.document.write(`
        <!DOCTYPE html>
        <html lang="pt-BR">
        <head>
            <meta charset="UTF-8">
            <title>Cupom de venda</title>
            <style>
                body{font-family:Arial;padding:20px}
                h2{text-align:center}
                p{text-align:center;font-size:12px}
                table{width:100%;border-collapse:collapse}
                td{padding:9px 2px;border-bottom:1px dashed #ccc;font-size:13px}
                .total{text-align:right;font-size:20px;font-weight:bold;margin-top:20px}
                .aviso{text-align:center;margin-top:25px;font-size:11px}
            </style>
        </head>
        <body>
            <h2>ELETRONIC</h2>
            <p>Cupom de venda não fiscal</p>
            <p>Venda nº ${venda.numero}<br>
            ${escapar(venda.data)}<br>
            Vendedor: ${escapar(venda.vendedor)}</p>
            <hr>
            <table>${itens}</table>
            <div class="total">TOTAL: ${moeda(venda.total)}</div>
            <div class="aviso">Documento fictício para controle interno.<br>Não possui validade fiscal.</div>
            <script>window.onload=function(){window.print()}<\/script>
        </body>
        </html>
    `);

    janela.document.close();
}

/* HISTÓRICO */

async function carregarHistorico() {
    try {
        const r = await api('historico');
        const tbody = document.getElementById('tabelaHistorico');

        if (!r.vendas.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty">Nenhuma venda registrada.</td></tr>';
            return;
        }

        tbody.innerHTML = r.vendas.map(v => `
            <tr>
                <td>#${v.numero}</td>
                <td>${escapar(v.data)}</td>
                <td>${escapar(v.vendedor)}</td>
                <td>${v.itens.length} produto(s)</td>
                <td><strong>${moeda(v.total)}</strong></td>
                <td><button class="secondary" onclick="verVenda('${v.id}')">Ver cupom</button></td>
            </tr>
        `).join('');

        window.vendasCarregadas = r.vendas;

    } catch(e) {
        mensagem(e.message);
    }
}

function verVenda(id) {
    const v = (window.vendasCarregadas || []).find(x => x.id === id);
    if (v) mostrarCupom(v);
}

/* MOVIMENTAÇÕES */

async function carregarMovimentacoes() {
    try {
        const r = await api('movimentacoes');
        const tbody = document.getElementById('tabelaMovimentacoes');

        if (!r.movimentacoes.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="empty">Nenhuma movimentação registrada.</td></tr>';
            return;
        }

        tbody.innerHTML = r.movimentacoes.map(m => `
            <tr>
                <td>${escapar(m.data)}</td>
                <td>${escapar(m.produto)}</td>
                <td><span class="tag ${m.tipo === 'Entrada' ? 'green' : 'red'}">${m.tipo}</span></td>
                <td>${m.quantidade}</td>
                <td>${escapar(m.usuario)}</td>
            </tr>
        `).join('');

    } catch(e) {
        mensagem(e.message);
    }
}

/* LEITOR DE QR CODE */

async function iniciarLeitor(destino) {
    destinoLeitor = destino;

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        mensagem('Este navegador não liberou acesso à câmera. Abra o sistema por HTTPS e tente novamente.');
        return;
    }

    if (!window.Html5Qrcode) {
        mensagem('A biblioteca de leitura não carregou. Atualize a página ou digite o código manualmente.');
        return;
    }

    if (leitorQR) {
        await pararLeitor();
    }

    const modal = document.getElementById('scannerModal');
    const area = document.getElementById('reader');

    area.innerHTML = '';
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');

    try {
        leitorQR = new Html5Qrcode('reader');

        await leitorQR.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 230, height: 180 }, aspectRatio: 1.4 },
            async texto => {
                const destinoAtual = destinoLeitor;
                const campo = document.getElementById(destinoAtual);

                if (campo) {
                    campo.value = texto;
                    campo.dispatchEvent(new Event('input', { bubbles: true }));
                }

                await pararLeitor();

                if (destinoAtual === 'buscaProduto') {
                    atualizarBusca();

                    const produto = produtos.find(p => String(p.codigo) === String(texto));
                    if (produto) {
                        adicionarCarrinho(texto);
                    } else {
                        mensagem('QR Code lido, mas não está vinculado a nenhum produto cadastrado.');
                    }
                } else {
                    mensagem('Código lido com sucesso.');
                }
            },
            () => {}
        );

    } catch(e) {
        if (leitorQR) {
            try {
                await leitorQR.stop();
                leitorQR.clear();
            } catch(err) {}
            leitorQR = null;
        }

        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        area.innerHTML = '';

        const detalhe = String(e && e.message ? e.message : e || '');
        if (detalhe.toLowerCase().includes('permission') ||
            detalhe.toLowerCase().includes('denied')) {
            mensagem('Permita o acesso à câmera nas configurações do navegador.');
        } else if (detalhe.toLowerCase().includes('secure') ||
                   detalhe.toLowerCase().includes('https')) {
            mensagem('A câmera exige que o sistema esteja aberto por uma conexão HTTPS.');
        } else {
            mensagem('Não foi possível abrir a câmera. Verifique a permissão, o HTTPS e se outra página está usando a câmera.');
        }
    }
}

async function pararLeitor() {
    const leitorAtual = leitorQR;
    leitorQR = null;

    if (leitorAtual) {
        try {
            if (leitorAtual.isScanning) {
                await leitorAtual.stop();
            }
        } catch(e) {}

        try {
            leitorAtual.clear();
        } catch(e) {}
    }

    const area = document.getElementById('reader');
    const modal = document.getElementById('scannerModal');

    if (area) area.innerHTML = '';
    if (modal) {
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
    }
}

// Fecha a câmera ao clicar fora da janela do leitor.
document.getElementById('scannerModal').addEventListener('click', function(e) {
    if (e.target === this) pararLeitor();
});

// Fecha a câmera com a tecla ESC.
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const modal = document.getElementById('scannerModal');
        if (modal && modal.classList.contains('open')) pararLeitor();
    }
});

iniciar();
</script>

</body>
</html>
