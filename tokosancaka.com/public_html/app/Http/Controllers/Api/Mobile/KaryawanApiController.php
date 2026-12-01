<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class KaryawanApiController extends Controller
{
    private function getOwnerId()
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return null;
        return $user->parent_id ?? $user->id_pengguna ?? $user->id;
    }

    public function index(Request $request)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $karyawan = Pengguna::where('parent_id', $ownerId)
            ->orderBy('id_pengguna', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $karyawan,
        ]);
    }

    public function store(Request $request)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'nama_lengkap' => 'required|string|max:150',
            'no_wa'        => 'nullable|string|max:30',
            'email'        => 'nullable|email|max:150',
            'password'     => 'required|string|min:6',
            'pin'          => 'nullable|digits:6',
            'akses_kasir'  => 'nullable|boolean',
        ]);

        if (empty($request->no_wa) && empty($request->email)) {
            return response()->json(['success' => false, 'message' => 'Isi minimal No. WA atau Email.'], 422);
        }

        $exists = Pengguna::where(function ($q) use ($request) {
            if ($request->no_wa) $q->orWhere('no_wa', $request->no_wa);
            if ($request->email) $q->orWhere('email', $request->email);
        })->exists();

        if ($exists) {
            return response()->json(['success' => false, 'message' => 'No. WA atau Email sudah terdaftar.'], 422);
        }

        $karyawan = Pengguna::create([
            'parent_id'     => $ownerId,
            'nama_lengkap'  => $request->nama_lengkap,
            'no_wa'         => $request->no_wa,
            'email'         => $request->email,
            'password_hash' => Hash::make($request->password),
            'pin'           => $request->pin ? Hash::make($request->pin) : null,
            'role'          => 'kasir',
            'akses_kasir'   => $request->boolean('akses_kasir', true) ? 1 : 0,
            'status'        => 'active',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Akun karyawan berhasil didaftarkan.',
            'data'    => $karyawan,
        ]);
    }

    public function update(Request $request, $id)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $karyawan = Pengguna::where('parent_id', $ownerId)
            ->where('id_pengguna', $id)
            ->first();

        if (!$karyawan) {
            return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan.'], 404);
        }

        $request->validate([
            'nama_lengkap' => 'required|string|max:150',
            'no_wa'        => 'nullable|string|max:30',
            'email'        => 'nullable|email|max:150',
            'password'     => 'nullable|string|min:6',
            'pin'          => 'nullable|digits:6',
            'akses_kasir'  => 'nullable|boolean',
        ]);

        $karyawan->nama_lengkap = $request->nama_lengkap;
        $karyawan->no_wa = $request->no_wa;
        $karyawan->email = $request->email;
        $karyawan->akses_kasir = $request->boolean('akses_kasir', true) ? 1 : 0;

        if (!empty($request->password)) {
            $karyawan->password_hash = Hash::make($request->password);
        }
        if (!empty($request->pin)) {
            $karyawan->pin = Hash::make($request->pin);
        }

        $karyawan->save();

        return response()->json([
            'success' => true,
            'message' => 'Data karyawan berhasil diperbarui.',
            'data'    => $karyawan,
        ]);
    }

    public function toggleAkses(Request $request)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $id = $request->input('id') ?? $request->input('karyawan_id');
        $karyawan = Pengguna::where('parent_id', $ownerId)
            ->where('id_pengguna', $id)
            ->first();

        if (!$karyawan) {
            return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan.'], 404);
        }

        $karyawan->akses_kasir = $request->boolean('akses_kasir') ? 1 : 0;
        $karyawan->save();

        return response()->json([
            'success' => true,
            'message' => 'Status akses kasir diperbarui.',
            'data'    => $karyawan,
        ]);
    }

    public function destroy($id)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $deleted = Pengguna::where('parent_id', $ownerId)
            ->where('id_pengguna', $id)
            ->delete();

        if (!$deleted) {
            return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Karyawan berhasil dihapus.',
        ]);
    }

    public function bulkDelete(Request $request)
    {
        $ownerId = $this->getOwnerId();
        if (!$ownerId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $ids = $request->input('ids', []);
        if (!is_array($ids) || empty($ids)) {
            return response()->json(['success' => false, 'message' => 'Tidak ada karyawan dipilih.'], 422);
        }

        Pengguna::where('parent_id', $ownerId)
            ->whereIn('id_pengguna', $ids)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Karyawan terpilih berhasil dihapus.',
        ]);
    }
}
