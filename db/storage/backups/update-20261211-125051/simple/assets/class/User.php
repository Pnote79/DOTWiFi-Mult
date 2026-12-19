<?php
class User
{
    private $dataFile;

    public function __construct($dataFile)
    {
        $this->dataFile = $dataFile;
    }

    // Fungsi untuk menghapus pengguna berdasarkan ID
    public function deleteUser($userId)
    {
        // Membaca data dari file JSON
        if (file_exists($this->dataFile)) {
            $data = json_decode(file_get_contents($this->dataFile), true);

            // Menyaring data pengguna untuk mencari userId yang cocok
            foreach ($data['users'] as $index => $user) {
                if ($user['id'] == $userId) {
                    unset($data['users'][$index]);

                    // Menyimpan kembali data setelah penghapusan
                    file_put_contents($this->dataFile, json_encode($data, JSON_PRETTY_PRINT));
                    return true; // Penghapusan berhasil
                }
            }
        }
        return false; // Pengguna tidak ditemukan
    }
}
?>
