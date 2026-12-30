<?php

namespace App\Models;

use CodeIgniter\Model;

class BookModel extends Model
{
    protected $DBGroup          = 'default';
    protected $table            = 'books';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = true;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'slug',
        'title',
        'author',
        'publisher',
        'isbn',
        'year',
        'rack_id',
        'category_id',
        'book_cover',
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';

    // Validation
    protected $validationRules      = [];
    protected $validationMessages   = [];
    protected $skipValidation       = false;
    protected $cleanValidationRules = true;

    // Callbacks
    protected $allowCallbacks = true;
    protected $beforeInsert   = [];
    protected $afterInsert    = [];
    protected $beforeUpdate   = [];
    protected $afterUpdate    = [];
    protected $beforeFind     = [];
    protected $afterFind      = [];
    protected $beforeDelete   = [];
    protected $afterDelete    = [];

    /**
     * Sertakan stok, kategori, dan rak.
     */
    public function withDetails(): static
    {
        $this->select('books.*, book_stock.quantity, categories.name as category, racks.name as rack, racks.floor')
            ->join('book_stock', 'books.id = book_stock.book_id', 'LEFT')
            ->join('categories', 'books.category_id = categories.id', 'LEFT')
            ->join('racks', 'books.rack_id = racks.id', 'LEFT');

        return $this;
    }

    public function search(?string $keyword): static
    {
        if ($keyword !== null && $keyword !== '') {
            $this->groupStart()
                ->like('books.title', $keyword, insensitiveSearch: true)
                ->orLike('books.slug', $keyword, insensitiveSearch: true)
                ->orLike('books.author', $keyword, insensitiveSearch: true)
                ->orLike('books.publisher', $keyword, insensitiveSearch: true)
                ->orWhere('books.isbn', $keyword)
                ->groupEnd();
        }

        return $this;
    }

    /**
     * Jumlah buku per nilai kolom, misalnya per rack_id atau category_id.
     *
     * @return array<int|string, int>
     */
    public function countsBy(string $column, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->select("{$column}, COUNT(*) AS total")
            ->whereIn($column, $ids)
            ->groupBy($column)
            ->findAll();

        return array_map('intval', array_column($rows, 'total', $column));
    }

    /**
     * Simpan buku beserta stoknya sebagai satu kesatuan.
     */
    public function saveWithStock(array $book, int $quantity): bool
    {
        return $this->inTransaction(function () use ($book, $quantity): bool {
            if (! $this->save($book)) {
                return false;
            }

            $bookId     = $book['id'] ?? $this->getInsertID();
            $stockModel = new BookStockModel();
            $stock      = $stockModel->where('book_id', $bookId)->first();

            return $stockModel->save(array_filter(['id' => $stock['id'] ?? null]) + [
                'book_id'  => $bookId,
                'quantity' => $quantity,
            ]);
        });
    }

    public function deleteWithStock(int|string $bookId): bool
    {
        return $this->inTransaction(fn (): bool => $this->delete($bookId)
            && (new BookStockModel())->where('book_id', $bookId)->delete());
    }

    private function inTransaction(callable $callback): bool
    {
        $this->db->transBegin();

        try {
            $isSaved = $callback() && $this->db->transStatus();
        } catch (\Throwable $e) {
            log_message('error', 'Book transaction failed: ' . $e->getMessage());
            $isSaved = false;
        }

        if ($isSaved) {
            $this->db->transCommit();
        } else {
            $this->db->transRollback();
            // Tanpa reset, transaksi berikutnya di koneksi ini ikut dianggap gagal.
            $this->db->resetTransStatus();
        }

        return $isSaved;
    }
}
