<?php

namespace App\Models;

use CodeIgniter\Model;

class LoanModel extends Model
{
    protected $DBGroup          = 'default';
    protected $table            = 'loans';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'book_id',
        'quantity',
        'member_id',
        'uid',
        'loan_date',
        'due_date',
        'return_date',
        'qr_code'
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
     * Jumlah hari kalender lewat jatuh tempo. Pengembalian kapan pun pada
     * hari jatuh tempo tidak terlambat (0).
     */
    public static function daysLate(string $dueDate, string $returnDate = 'now'): int
    {
        $due      = new \DateTimeImmutable((new \DateTimeImmutable($dueDate))->format('Y-m-d'));
        $returned = new \DateTimeImmutable((new \DateTimeImmutable($returnDate))->format('Y-m-d'));

        return max(0, (int) $due->diff($returned)->format('%r%a'));
    }

    /**
     * Jumlah eksemplar buku yang sedang dipinjam.
     */
    public function borrowedQuantity(int|string $bookId): int
    {
        return $this->borrowedQuantities([$bookId])[$bookId] ?? 0;
    }

    /**
     * Jumlah eksemplar yang sedang dipinjam untuk beberapa buku sekaligus.
     *
     * @return array<int|string, int>
     */
    public function borrowedQuantities(array $bookIds): array
    {
        if ($bookIds === []) {
            return [];
        }

        $rows = $this->select('book_id')
            ->selectSum('quantity')
            ->whereIn('book_id', $bookIds)
            ->where('return_date', null)
            ->groupBy('book_id')
            ->findAll();

        return array_map('intval', array_column($rows, 'quantity', 'book_id'));
    }

    /**
     * Sertakan data anggota dan buku. Kolom loans dipilih terakhir agar
     * id, uid, dan qr_code selalu milik peminjaman.
     */
    public function withMemberAndBook(): static
    {
        $this->select('members.*, members.uid as member_uid, books.*, loans.*, loans.qr_code as loan_qr_code')
            ->join('members', 'loans.member_id = members.id', 'LEFT')
            ->join('books', 'loans.book_id = books.id', 'LEFT');

        return $this;
    }

    /**
     * Sertakan stok, rak, dan kategori buku. Dipakai setelah withMemberAndBook().
     */
    public function withBookDetails(): static
    {
        $this->select('book_stock.quantity as book_stock, racks.name as rack, categories.name as category')
            ->join('book_stock', 'books.id = book_stock.book_id', 'LEFT')
            ->join('racks', 'books.rack_id = racks.id', 'LEFT')
            ->join('categories', 'books.category_id = categories.id', 'LEFT');

        return $this;
    }

    /**
     * Sertakan denda yang tidak dibatalkan.
     *
     * @param string $type LEFT, atau INNER untuk hanya mengambil yang didenda
     */
    public function withFine(string $type = 'LEFT'): static
    {
        $this->select('fines.id as fine_id, fines.loan_id, fines.fine_amount, fines.amount_paid, fines.paid_at')
            ->join('fines', 'fines.loan_id = loans.id AND fines.deleted_at IS NULL', $type, false);

        return $this;
    }

    public function active(): static
    {
        $this->where('loans.deleted_at', null)->where('loans.return_date', null);

        return $this;
    }

    public function returned(): static
    {
        $this->where('loans.deleted_at', null)->where('loans.return_date IS NOT NULL');

        return $this;
    }

    /**
     * Cari berdasarkan anggota, buku, atau UID. Dipakai setelah withMemberAndBook().
     */
    public function search(?string $keyword): static
    {
        if ($keyword !== null && $keyword !== '') {
            $this->groupStart()
                ->like('members.first_name', $keyword, insensitiveSearch: true)
                ->orLike('members.last_name', $keyword, insensitiveSearch: true)
                ->orLike('members.email', $keyword, insensitiveSearch: true)
                ->orLike('books.title', $keyword, insensitiveSearch: true)
                ->orLike('books.slug', $keyword, insensitiveSearch: true)
                ->orLike('books.author', $keyword, insensitiveSearch: true)
                ->orLike('books.publisher', $keyword, insensitiveSearch: true)
                ->orWhere('loans.uid', $keyword)
                ->orWhere('members.uid', $keyword)
                ->groupEnd();
        }

        return $this;
    }
}
