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
        $row = $this->builder()
            ->selectSum('quantity')
            ->where('book_id', $bookId)
            ->where('return_date', null)
            ->get()->getRowArray();

        return (int) ($row['quantity'] ?? 0);
    }
}
