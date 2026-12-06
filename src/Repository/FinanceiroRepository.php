<?php

namespace App\Repository;

use App\Entity\Financeiro;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Financeiro>
 *
 * @method Financeiro|null find($id, $lockMode = null, $lockVersion = null)
 * @method Financeiro|null findOneBy(array $criteria, array $orderBy = null)
 * @method Financeiro[]    findAll()
 * @method Financeiro[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class FinanceiroRepository extends ServiceEntityRepository
{
    private $conn;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Financeiro::class);
        $this->conn = $this->getEntityManager()->getConnection();
    }

    public function findFinanceiro($baseId, int $financeiroId): ?Financeiro
    {
        $sql = "SELECT *
            FROM homepet_{$baseId}.venda
            WHERE estabelecimento_id = '{$baseId}' AND id = :id";

        $stmt = $this->conn->executeQuery($sql, ['id' => $financeiroId]);
        $dados = $stmt->fetchAssociative();

        if (!$dados) {
            return null; // Retorna null se não encontrar o registro
        }

/*
// Criando e preenchendo um objeto da entidade `Financeiro`
$financeiro = new Financeiro();
$financeiro->setId($dados['id']);
$financeiro->setDescricao($dados['descricao']);
$financeiro->setValor((float) $dados['valor']);
$financeiro->setData(new \DateTime($dados['data']));
$financeiro->setPetId($dados['pet_id']);

return $financeiro; // Retorna um objeto válido
 */
    }

    public function findAllFinanceiro($baseId, $financeiroId): array
    {
        $sql = "SELECT id, descricao, toal, data, pet_id, pet_nome
                FROM homepet_{$baseId}.venda
                LEFT JOIN pet ON (pet.id = venda.pet_id)
                WHERE estabelecimento_id = '{$baseId}' AND id = :id";

        $stmt = $this->conn->executeQuery($sql, ['id' => $financeiroId]);
        return $stmt->fetchAllAssociative();
    }

    public function findByDate($baseId, \DateTime $data): array
    {
        $sql = "SELECT
                    MIN(f.id) as id,
                    c.nome AS dono_nome,
                    GROUP_CONCAT(DISTINCT p.nome SEPARATOR ', ') AS pets,
                    SUM(f.total) AS total_valor,
                    DATE(f.data) AS data
                FROM homepet_{$baseId}.venda f
                LEFT JOIN homepet_{$baseId}.pet p ON f.pet_id = p.id
                LEFT JOIN homepet_{$baseId}.cliente c ON p.dono_id = c.id
                WHERE f.estabelecimento_id = :baseId
                  AND DATE(f.data) = :data
                  AND f.status NOT IN ('Inativa', 'Pendente', 'Carrinho')
                GROUP BY c.id, DATE(f.data)
                ORDER BY c.nome";

        $stmt = $this->conn->executeQuery($sql, [
            'baseId' => $baseId,
            'data' => $data->format('Y-m-d'),
        ]);
        return $stmt->fetchAllAssociative();
    }

    /**
     * Consolida os recebimentos por forma de pagamento no período.
     * Vendas com pagamento dividido usam venda_pagamento; vendas antigas ou
     * simples usam venda.metodo_pagamento e venda.total, sem duplicidade.
     */
    public function getResumoFormasPagamentoPeriodo(int $baseId, \DateTime $dataInicio, \DateTime $dataFim): array
    {
        $dataFimExclusiva = (clone $dataFim)->modify('+1 day')->setTime(0, 0, 0);

        $sql = "SELECT forma_pagamento, SUM(valor) AS total, COUNT(*) AS quantidade
                FROM (
                    SELECT
                        CASE
                            WHEN LOWER(TRIM(metodo)) IN ('dinheiro', 'cash') THEN 'Dinheiro'
                            WHEN LOWER(TRIM(metodo)) IN ('pix') THEN 'PIX'
                            WHEN LOWER(TRIM(metodo)) IN ('debito', 'débito', 'cartao_debito', 'cartão débito', 'cartao de debito', 'cartão de débito') THEN 'Cartão de débito'
                            WHEN LOWER(TRIM(metodo)) IN ('credito', 'crédito', 'cartao_credito', 'cartão crédito', 'cartao de credito', 'cartão de crédito') THEN 'Cartão de crédito'
                            ELSE 'Não informado'
                        END AS forma_pagamento,
                        valor
                    FROM (
                        SELECT vp.metodo, vp.valor
                        FROM homepet_{$baseId}.venda_pagamento vp
                        INNER JOIN homepet_{$baseId}.venda v
                            ON v.id = vp.venda_id
                           AND v.estabelecimento_id = vp.estabelecimento_id
                        WHERE vp.estabelecimento_id = :baseId
                          AND v.data >= :dataInicio
                          AND v.data < :dataFim
                          AND v.status NOT IN ('Inativa', 'Pendente', 'Carrinho', 'Aberta', 'Cancelada')

                        UNION ALL

                        SELECT v.metodo_pagamento AS metodo, v.total AS valor
                        FROM homepet_{$baseId}.venda v
                        WHERE v.estabelecimento_id = :baseId
                          AND v.data >= :dataInicio
                          AND v.data < :dataFim
                          AND v.status NOT IN ('Inativa', 'Pendente', 'Carrinho', 'Aberta', 'Cancelada')
                          AND NOT EXISTS (
                              SELECT 1
                              FROM homepet_{$baseId}.venda_pagamento vp2
                              WHERE vp2.venda_id = v.id
                                AND vp2.estabelecimento_id = v.estabelecimento_id
                          )
                    ) recebimentos
                ) consolidados
                GROUP BY forma_pagamento
                ORDER BY FIELD(forma_pagamento, 'Dinheiro', 'PIX', 'Cartão de débito', 'Cartão de crédito', 'Não informado')";

        $linhas = $this->conn->fetchAllAssociative($sql, [
            'baseId' => $baseId,
            'dataInicio' => $dataInicio->format('Y-m-d 00:00:00'),
            'dataFim' => $dataFimExclusiva->format('Y-m-d 00:00:00'),
        ]);

        $totalGeral = 0.0;
        foreach ($linhas as &$linha) {
            $linha['total'] = (float) $linha['total'];
            $linha['quantidade'] = (int) $linha['quantidade'];
            $totalGeral += $linha['total'];
        }
        unset($linha);

        return [
            'itens' => $linhas,
            'total' => $totalGeral,
        ];
    }

    public function getRelatorioPorPeriodo($baseId, \DateTime $dataInicio, \DateTime $dataFim): array
    {
        $sql = "SELECT DATE(f.data) as data, SUM(f.total) as total, p.nome AS pet_nome, c.nome AS cliente_nome
                FROM homepet_{$baseId}.venda f
                LEFT JOIN homepet_{$baseId}.pet p ON (p.id = f.pet_id)
                LEFT JOIN homepet_{$baseId}.cliente c ON (c.id = p.dono_id)

                WHERE f.estabelecimento_id = :baseId
                  AND f.data BETWEEN :dataInicio AND :dataFim
                  AND f.status NOT IN ('Inativa', 'Pendente', 'Carrinho')
                GROUP BY DATE(f.data)
                ORDER BY DATE(f.data) DESC";

        return $this->conn->fetchAllAssociative($sql, [
            'baseId' => $baseId,
            'dataInicio' => $dataInicio->format('Y-m-d'),
            'dataFim' => $dataFim->format('Y-m-d'),
        ]);
    }

    public function save($baseId, Financeiro $financeiro, bool $inativo = false): void
    {
        $descricao = $financeiro->getDescricao();
        $valor = $financeiro->getValor();
        $data = $financeiro->getData()->format('Y-m-d');
        $petId = $financeiro->getPetId() ?? null;
        $status = $inativo ? 'inativo' : ($financeiro->getStatus() ?? null);
        $inativar = $inativo ? 1 : 0;
        $origem = $financeiro->getOrigem() ?? 'pdv'; // Define origem padrão como pdv

        // tenta ler quantidade de diárias do objeto ou do POST
        $qtdDiarias = method_exists($financeiro, 'getQuantidadeDiarias')
        ? (int) $financeiro->getQuantidadeDiarias()
        : (int) ($_POST['quantidade_diarias'] ?? 1);

        // SQL base - insere na tabela venda
        $sql = "INSERT INTO homepet_{$baseId}.venda
                (estabelecimento_id, pet_id, total, data, status, inativar, origem)
                VALUES (:estabelecimento_id, :pet_id, :total, :data, :status, :inativar, :origem)";

        // se for internação com várias diárias → cria vários registros
        if (stripos($descricao, 'internação') !== false && $qtdDiarias > 1) {
            for ($i = 1; $i <= $qtdDiarias; $i++) {
                $this->conn->executeQuery($sql, [
                    'estabelecimento_id' => $baseId,
                    'pet_id' => $petId,
                    'total' => $valor,
                    'data' => $data,
                    'status' => $status,
                    'inativar' => $inativar,
                    'origem' => $origem,
                ]);
            }
            return; // encerra aqui
        }

        // se não for internação ou só 1 diária → grava normalmente
        $this->conn->executeQuery($sql, [
            'estabelecimento_id' => $baseId,
            'pet_id' => $petId,
            'total' => $valor,
            'data' => $data,
            'status' => $status,
            'inativar' => $inativar,
            'origem' => $origem,
        ]);
    }

    /**
     * Insere uma entrada paga no financeiro (ex.: venda concluída na clínica).
     * Substitui o antigo persist()/flush() do ORM no controller.
     */
    public function inserirEntrada(int $baseId, array $dados): void
    {
        $sql = "INSERT INTO homepet_{$baseId}.financeiro
                    (estabelecimento_id, descricao, valor, data, metodo_pagamento,
                     origem, status, tipo)
                VALUES
                    (:estabelecimento_id, :descricao, :valor, NOW(), :metodo_pagamento,
                     :origem, :status, :tipo)";

        $this->conn->executeStatement($sql, [
            'estabelecimento_id' => $baseId,
            'descricao' => $dados['descricao'],
            'valor' => $dados['valor'],
            'metodo_pagamento' => $dados['metodo_pagamento'],
            'origem' => $dados['origem'] ?? 'clinica',
            'status' => $dados['status'] ?? 'Pago',
            'tipo' => $dados['tipo'] ?? 'ENTRADA',
        ]);
    }

    public function update($baseId, Financeiro $financeiro): void
    {
        $sql = "UPDATE homepet_{$baseId}.financeiro
                SET descricao = :descricao, valor = :valor, data = :data, pet_id = :pet_id
                WHERE estabelecimento_id = '{$baseId}' AND id = :id";

        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue('descricao', $financeiro->getDescricao());
        $stmt->bindValue('valor', $financeiro->getValor());
        $stmt->bindValue('data', $financeiro->getData()->format('Y-m-d'));
        $stmt->bindValue('pet_id', $financeiro->getPetId() ?? null);
        $stmt->bindValue('id', $financeiro->getId());
        $stmt->execute();
    }

    /**
     * TODO
     * NÃO SE DEVE DELETAR DADOS DA BASE DE DADOS
     * MUDA APENAS O STATUS PARA INATIVO
     */
    public function delete($baseId, int $id): void
    {
        $sql = "DELETE FROM homepet_{$baseId}.financeiro WHERE estabelecimento_id = '{$baseId}' AND id = :id";
        $this->conn->executeQuery($sql, ['id' => $id]);
    }

    public function relatorioHome($baseId)
    {
        $sql = "SELECT 
                    (SELECT COUNT(*) FROM homepet_{$baseId}.agendamento 
                     WHERE estabelecimento_id = {$baseId} AND concluido = 1) AS totalAgendamento,
                    
                    (SELECT COUNT(*) FROM homepet_{$baseId}.agendamento 
                     WHERE estabelecimento_id = {$baseId} AND concluido = 1 AND DATE(data) = DATE(NOW())) AS totalAgendamentoDia,
                    
                    (SELECT COUNT(*) FROM homepet_{$baseId}.pet 
                     WHERE estabelecimento_id = {$baseId}) AS totalAnimal,
                    
                    (SELECT SUM(total) FROM homepet_{$baseId}.venda 
                     WHERE estabelecimento_id = {$baseId} 
                     AND MONTH(data) = MONTH(NOW()) 
                     AND YEAR(data) = YEAR(NOW())
                     AND status NOT IN ('Inativa', 'Pendente', 'Carrinho')) AS lucroTotal,
                    
                    (SELECT SUM(total) FROM homepet_{$baseId}.venda 
                     WHERE estabelecimento_id = {$baseId}
                     AND DATE(data) = DATE(NOW())) AS lucroDiario";
        $query = $this->conn->executeQuery($sql);
        return $query->fetchAssociative();

    }

    public function totalAgendamento($baseId)
    {
        $sql = "SELECT COUNT(*) AS totalAgendamento
        FROM homepet_{$baseId}.agendamento
        WHERE estabelecimento_id = '{$baseId}' AND concluido = 1";

        $query = $this->conn->executeQuery($sql);
        return $query->fetchAssociative();
    }

    public function totalAgendamentoDia($baseId)
    {
        $sql = "SELECT COUNT(*) AS totalAgendamento
        FROM homepet_{$baseId}.agendamento
        WHERE estabelecimento_id = '{$baseId}' AND concluido = 1 AND DATE(data) = DATE(NOW())";

        $query = $this->conn->executeQuery($sql);
        return $query->fetchAssociative();
    }

    public function totalAnimais($baseId)
    {
        $sql = "SELECT COUNT(*) AS totalAnimal
        FROM homepet_{$baseId}.pet
        WHERE estabelecimento_id = '{$baseId}'";

        $query = $this->conn->query($sql);
        return $query->fetch();
    }

    public function totalLucro($baseId)
    {
        $sql = "SELECT sum(valor) AS lucroTotal
        FROM homepet_{$baseId}.financeiro
        WHERE estabelecimento_id = '{$baseId}'";

        $query = $this->conn->query($sql);
        return $query->fetch();
    }

    public function totalLucroPorMes($baseId, $mes = null, $ano = null)
    {
        $mes = $mes ?? date('m');
        $ano = $ano ?? date('Y');

        $sql = "SELECT SUM(total) AS lucroTotal
                FROM homepet_{$baseId}.venda
                WHERE estabelecimento_id = :baseId
                  AND MONTH(data) = :mes
                  AND YEAR(data) = :ano
                  AND status NOT IN ('Inativa', 'Pendente', 'Carrinho')";

        $stmt = $this->conn->prepare($sql);
        $result = $stmt->executeQuery([
            'baseId' => $baseId,
            'mes' => $mes,
            'ano' => $ano,
        ]);

        return $result->fetchAssociative();
    }

    /**
     * Receita diária para o gráfico da home.
     * Considera apenas os últimos $dias dias (incluindo hoje), agrupa por DIA
     * (e não por datetime) e ignora vendas que não geraram receita.
     */
    public function lucroDiario($baseId, int $dias = 30): array
    {
        $inicio = (new \DateTime('today'))->modify('-' . ($dias - 1) . ' days')->format('Y-m-d 00:00:00');

        $sql = "SELECT DATE(data) AS data, SUM(total) AS valor
                FROM homepet_{$baseId}.venda
                WHERE estabelecimento_id = :baseId
                  AND data >= :inicio
                  AND status NOT IN ('Inativa', 'Pendente', 'Carrinho', 'Cancelada')
                GROUP BY DATE(data)
                ORDER BY DATE(data) ASC";

        return $this->conn->executeQuery($sql, [
            'baseId' => $baseId,
            'inicio' => $inicio,
        ])->fetchAllAssociative();
    }

    public function verificaPagamentoExistente($baseId, $petId, $valor, $dataReferencia): bool
    {
        $sql = "SELECT COUNT(*) FROM homepet_{$baseId}.financeiro
                WHERE estabelecimento_id = '{$baseId}'
                    AND pet_id = :pet_id
                    AND valor = :valor
                    AND DATE(data) = :data_referencia
                    AND descricao = 'Hospedagem do Pet'";

        return (bool) $this->conn->fetchOne($sql, [
            'pet_id' => $petId,
            'valor' => $valor,
            'data_referencia' => (new \DateTime($dataReferencia))->format('Y-m-d'),
        ]);
    }

    public function somarPorDescricao($baseId, $descricaoParcial, \DateTime $inicio, \DateTime $fim): float
    {
        $sql = "SELECT SUM(valor) FROM homepet_{$baseId}.financeiro
                WHERE estabelecimento_id = :base_id
                  AND descricao LIKE :descricao
                  AND data BETWEEN :inicio AND :fim
                  AND (status IS NULL OR status != 'inativo')";

        return (float) $this->conn->fetchOne($sql, [
            'base_id' => $baseId,
            'descricao' => '%' . $descricaoParcial . '%',
            'inicio' => $inicio->format('Y-m-d'),
            'fim' => $fim->format('Y-m-d'),
        ]);
    }

    public function buscarPorPet(int $baseId, int $petId): array
    {
        $sql = "SELECT *
                FROM homepet_{$baseId}.financeiro
                WHERE estabelecimento_id = :baseId AND pet_id = :petId
                ORDER BY data DESC";

        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue('baseId', $baseId);
        $stmt->bindValue('petId', $petId);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    public function regulaBase()
    {
        $sql = "SET GLOBAL sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))";

        $this->conn->executeQuery($sql);
    }

    public function findTotalByDate(int $baseId, $data): array
    {
        $sql = "SELECT f.id, DATE(f.data) AS data, SUM(f.total) AS total_valor, c.nome AS dono_nome, GROUP_CONCAT(DISTINCT p.nome SEPARATOR ', ') AS pets
            FROM homepet_{$baseId}.venda f
            LEFT JOIN homepet_{$baseId}.pet p ON f.pet_id = p.id
            LEFT JOIN homepet_{$baseId}.cliente c ON p.dono_id = c.id
            WHERE f.estabelecimento_id = $baseId
              AND DATE(f.data) = DATE('{$data}')
              AND f.status NOT IN ('Inativa', 'Pendente', 'Aberta')
            GROUP BY c.id, DATE(f.data)
            ORDER BY data DESC";

        $result = $this->conn->executeQuery($sql);
        return $result->fetchAllAssociative();
    }

    public function findTotalByDateAndOrigem(int $baseId, $data, string $origem): array
    {
        $sql = "SELECT f.id, DATE(f.data) AS data, SUM(f.total) AS total_valor, c.nome AS dono_nome, GROUP_CONCAT(DISTINCT p.nome SEPARATOR ', ') AS pets, f.origem
            FROM homepet_{$baseId}.venda f
            LEFT JOIN homepet_{$baseId}.pet p ON f.pet_id = p.id
            LEFT JOIN homepet_{$baseId}.cliente c ON p.dono_id = c.id
            WHERE f.estabelecimento_id = $baseId
              AND DATE(f.data) = DATE('{$data}')
              AND f.origem = :origem
              AND f.status NOT IN ('Inativa', 'Pendente', 'Aberta')
            GROUP BY c.id, DATE(f.data)
            ORDER BY data DESC";

        $result = $this->conn->executeQuery($sql, ['origem' => $origem]);
        return $result->fetchAllAssociative();
    }

    public function inativar($baseId, int $id): void
    {
        $sql = "UPDATE homepet_{$baseId}.venda
                SET status = 'Pendente', inativar = 1
                WHERE estabelecimento_id = :baseId AND id = :id";

        $this->conn->executeQuery($sql, [
            'baseId' => $baseId,
            'id' => $id,
        ]);
    }

    public function findInativos(int $baseId, ?int $petId = null): array
    {
        $sql = "SELECT f.id, f.observacao AS descricao, f.total, f.data, f.pet_id,
                       p.nome AS pet_nome, c.nome AS dono_nome, COALESCE(f.metodo_pagamento, 'Dinheiro') AS metodo_pagamento,
                       'venda' AS tipo
                  FROM homepet_{$baseId}.venda f
             LEFT JOIN homepet_{$baseId}.pet p ON f.pet_id = p.id
             LEFT JOIN homepet_{$baseId}.cliente c ON p.dono_id = c.id
                 WHERE f.estabelecimento_id = :baseId
                   AND f.status = 'Inativa'";

        $params = ['baseId' => $baseId];

        if ($petId) {
            $sql .= " AND f.pet_id = :petId";
            $params['petId'] = $petId;
        }

        $sql .= " ORDER BY f.data DESC";

        return $this->conn->fetchAllAssociative($sql, $params);
    }

    public function buscarAtivosPorPet(int $baseId, int $petId): array
    {
        $sql = "SELECT *
                FROM homepet_{$baseId}.venda
                WHERE estabelecimento_id = :baseId
                  AND pet_id = :petId
                  AND status NOT IN ('Inativa', 'Pendente', 'Aberta')
                ORDER BY data DESC";

        return $this->conn->fetchAllAssociative($sql, [
            'baseId' => $baseId,
            'petId' => $petId,
        ]);
    }

    public function novoRegistroFinanceiro($baseId, $data)
    {
        $sql = "INSERT INTO homepet_{$baseId}.financeiro (descricao, valor, data, pet_id, estabelecimento_id) VALUES
            (:descricao, :valor, :data, :pet_id, :estabelecimento_id )";

        $this->conn->executeStatement($sql, [
            'descricao' => $data['descricao'],
            'valor' => $data['valor'],
            'data' => $data['data'],
            'pet_id' => $data['pet_id'],
            'estabelecimento_id' => $baseId,
        ]);
    }

}