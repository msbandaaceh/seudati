<?php

/**
 * @property Model $model
 */

class HalamanUtama extends MY_Controller
{
    public function index()
    {
        #die(var_dump($this->session->all_userdata()));
        $data['peran'] = $this->session->userdata('peran');
        $data['page'] = 'dashboard';

        $this->load->view('layout', $data);
    }

    public function get_hari_libur_kalender()
    {
        session_write_close();
        $start = $this->input->get('start');
        $end = $this->input->get('end');

        $data_hari_libur = $this->model->get_hari_libur_kalender($start, $end);

        $events = [];

        foreach ($data_hari_libur as $libur) {
            $events[] = [
                'id' => 'libur_' . $libur['tgl'],
                'title' => $libur['ket'] ?? 'Hari Libur',
                'start' => $libur['tgl'],
                'color' => '#dc3545',
                'display' => 'background',
                'extendedProps' => [
                    'tipe' => 'hari_libur',
                    'keterangan' => $libur['ket'] ?? 'Hari Libur'
                ]
            ];
        }

        echo json_encode($events);
    }

    private function hitung_hari_kerja($tahun, $bulan)
    {
        session_write_close();
        // jumlah hari dalam bulan
        $jumlah_hari = date('t', strtotime("$tahun-$bulan-01"));

        // ambil daftar hari libur untuk 1 bulan penuh
        $tgl_awal = "$tahun-$bulan-01";
        $tgl_akhir = "$tahun-$bulan-$jumlah_hari";
        $data_hari_libur = $this->model->get_hari_libur_kalender($tgl_awal, $tgl_akhir);

        // convert libur ke array lookup supaya pengecekan cepat O(1)
        $daftar_libur = array_column($data_hari_libur, 'tgl');
        $libur_lookup = array_flip($daftar_libur);

        // hitung hari kerja
        $hari_weekend = 0;
        $hari_libur_bukan_weekend = 0;
        for ($i = 1; $i <= $jumlah_hari; $i++) {
            $tanggal = sprintf('%04d-%02d-%02d', $tahun, $bulan, $i);
            $hari_ke = date('w', strtotime($tanggal)); // 0 Minggu, 6 Sabtu

            if ($hari_ke == 0 || $hari_ke == 6) {
                $hari_weekend++;
            } elseif (isset($libur_lookup[$tanggal])) {
                $hari_libur_bukan_weekend++;
            }
        }

        $hari_kerja = $jumlah_hari - $hari_weekend - $hari_libur_bukan_weekend;

        if ($bulan < 10) {
            $bulan = '0' . $bulan;
        }

        return [
            'total_hari' => $jumlah_hari,
            'hari_weekend' => $hari_weekend,
            'hari_libur' => count($data_hari_libur),
            'hari_libur_bukan_weekend' => $hari_libur_bukan_weekend,
            'hari_kerja' => $hari_kerja,
            'bulan' => $this->tanggalhelper->convertMonthDate($tahun . '-' . $bulan . '-01')
        ];
    }

    private function hitung_hari_kerja_bulan_ini()
    {
        return $this->hitung_hari_kerja(date('Y'), date('m'));
    }

    public function hitung_hari_kerja_ajax()
    {
        session_write_close();
        $tahun = $this->input->post('tahun');
        $bulan = $this->input->post('bulan');

        $result = $this->hitung_hari_kerja($tahun, $bulan);
        echo json_encode($result);
    }

    public function page($halaman)
    {
        // Amanin nama file view agar tidak sembarang file bisa diload
        $allowed = [
            'dashboard',
            'panduan',
            'dokumentasi',
            'legal_cuti',
            'legal_diklat',
            'izin_keluar',
            'izin_diklat',
            'cuti',
            'validasi_izin_keluar',
            'validasi_izin_diklat',
            'validasi_cuti_atasan',
            'validasi_cuti_ppk',
            'register_izin_keluar',
            'register_izin_diklat',
            'register_cuti',
            'laporan_izin_keluar',
            'laporan_izin_diklat',
            'laporan_cuti',
            'tgl_merah',
            'sisa_cuti',
            'kalender_cuti',
        ];

        if (in_array($halaman, $allowed)) {
            $data['peran'] = $this->session->userdata('peran');
            $data['page'] = $halaman;
            if ($halaman == 'dashboard') {
                $data['hari_kerja'] = $this->hitung_hari_kerja_bulan_ini();
            }

            $this->load->view($halaman, $data);
        } else {
            show_404();
        }
    }

    public function cek_token_sso()
    {
        $token = $this->input->cookie('sso_token');
        $cookie_domain = $this->config->item('sso_server');

        if (empty($token)) {
            echo json_encode(['valid' => false, 'message' => 'Tidak ada token SSO', 'url' => $cookie_domain . 'login']);
            return;
        }

        $result = $this->apihelper->introspect('api/cek_token', $token);
        $data = $result['response'];

        if (is_array($data) && $data['status'] == 'success') {
            echo json_encode(['valid' => true]);
            return;
        }

        // Tier 2: token gagal → bedakan penyebab.
        $status = is_array($data) ? ($data['status'] ?? '') : '';

        if ($status == 'failed') {
            // Akses kadaluarsa → coba refresh token dari cookie.
            $refreshCookie = $this->input->cookie('sso_refresh_token');
            if (!empty($refreshCookie)) {
                $res = $this->apihelper->refresh($refreshCookie);
                $resp = $res['response'];
                if (is_array($resp) && $resp['status'] == 'success' && !empty($resp['access'])) {
                    $retry = $this->apihelper->introspect('api/cek_token', $resp['access']);
                    $rdata = $retry['response'];
                    if (is_array($rdata) && $rdata['status'] == 'success') {
                        echo json_encode(['valid' => true, 'refreshed' => true]);
                        return;
                    }
                }
            }
            // Refresh gagal → paksa logout terpusat.
            $this->apihelper->revoke($this->session->userdata('userid'), 'logout');
            echo json_encode(['valid' => false, 'message' => 'Sesi berakhir, silakan login ulang', 'url' => $cookie_domain . 'login', 'expired' => true]);
            return;
        }

        if ($status == 'revoked' || $status == 'blocked') {
            $this->apihelper->revoke($this->session->userdata('userid'), $status == 'blocked' ? 'block' : 'logout');
            echo json_encode(['valid' => false, 'message' => 'Akun tidak aktif/dicabut', 'url' => $cookie_domain . 'login', 'blocked' => ($status == 'blocked')]);
            return;
        }

        echo json_encode(['valid' => false, 'message' => 'Token Expired, Silakan login ulang', 'url' => $cookie_domain . 'login']);
    }

    public function keluar()
    {
        $sso_server = $this->config->item('sso_server');
        // Tier 2: cabut semua token SSO user ini (revoke terpusat) SEBELUM
        // redirect ke logout SSO. SSO /keluar juga revoke, jadi dua lapis aman.
        $userid = $this->session->userdata('userid');
        if ($userid) {
            $this->apihelper->revoke($userid, 'logout');
        }
        $this->session->sess_destroy();
        redirect($sso_server . '/keluar');
    }

    public function show_pegawai()
    {
        $data = [
            "tabel" => "v_users",
            "kolom_seleksi" => "status_pegawai",
            "seleksi" => "1"
        ];

        $users = $this->apihelper->get('apiclient/get_data_seleksi', $data);

        $pegawai = array();
        if ($users['status_code'] === 200) {
            foreach ($users['response']['data'] as $item) {
                $pegawai[$item['pegawai_id']] = $item['fullname'];
            }
        }

        $pegawai_ = form_dropdown('pegawai', $pegawai, '', 'class = "form-control select2" onchange="inputCutiAdmin(this.value)" id="pegawai"');

        echo json_encode(
            array(
                'judul' => 'INPUT REGISTER CUTI',
                'pegawai' => $pegawai_,
            )
        );
    }

    public function show_role()
    {
        $id = $this->input->post('id');
        $data = [
            "tabel" => "v_users",
            "kolom_seleksi" => "status_pegawai",
            "seleksi" => "1"
        ];

        $users = $this->apihelper->get('apiclient/get_data_seleksi', $data);

        $pegawai = array();
        if ($users['status_code'] === 200) {
            foreach ($users['response']['data'] as $item) {
                $pegawai[$item['userid']] = $item['fullname'];
            }
        }

        if ($id != '-1') {
            $query = $this->model->get_seleksi('peran', 'id', $id);

            echo json_encode(
                array(
                    'pegawai' => $users['response']['data'],
                    'role' => $pegawai,
                    'id' => $query->row()->id,
                    'editPegawai' => $query->row()->userid,
                    'editPeran' => $query->row()->role
                )
            );
        } else {
            $dataPeran = $this->model->get_data_peran();
            #die(var_dump($dataPeran));

            echo json_encode(
                array(
                    'pegawai' => $users['response']['data'],
                    'role' => $pegawai,
                    'data_peran' => $dataPeran
                )
            );
        }

        return;
    }

    public function simpan_peran()
    {
        $id = $this->input->post('id');
        $pegawai = $this->input->post('pegawai');
        $peran = $this->input->post('peran');

        if ($id) {
            $data = array(
                'userid' => $pegawai,
                'role' => $peran,
                'modified_by' => $this->session->userdata('fullname'),
                'modified_on' => date('Y-m-d H:i:s')
            );

            $query = $this->model->pembaharuan_data('peran', $data, 'id', $id);
        } else {
            $query = $this->model->get_seleksi('peran', 'userid', $pegawai);
            if ($query->num_rows() > 0) {
                echo json_encode(['success' => 2, 'message' => 'Pegawai tersebut sudah memiliki peran']);
            }

            $data = array(
                'userid' => $pegawai,
                'role' => $peran,
                'created_by' => $this->session->userdata('fullname'),
                'created_on' => date('Y-m-d H:i:s')
            );

            $query = $this->model->simpan_data('peran', $data);
        }

        if ($query === 1) {
            echo json_encode(['success' => 1, 'message' => 'Penunjukan Peran Pegawai Berhasil']);
        } else {
            echo json_encode(['success' => 3, 'message' => 'Gagal Menunjuk Peran Pegawai']);
        }
    }

    public function aktif_peran()
    {
        $id = $this->input->post('id');

        $data = array(
            'hapus' => '0',
            'modified_by' => $this->session->userdata('username'),
            'modified_on' => date('Y-m-d H:i:s')
        );

        $query = $this->model->pembaharuan_data('peran', $data, 'id', $id);
        if ($query == '1') {
            echo json_encode(
                array(
                    'st' => '1'
                )
            );
        } else {
            echo json_encode(
                array(
                    'st' => '0'
                )
            );
        }
    }

    public function blok_peran()
    {
        $id = $this->input->post('id');

        $data = array(
            'hapus' => '1',
            'modified_by' => $this->session->userdata('username'),
            'modified_on' => date('Y-m-d H:i:s')
        );

        $query = $this->model->pembaharuan_data('peran', $data, 'id', $id);
        if ($query == '1') {
            echo json_encode(
                array(
                    'st' => '1'
                )
            );
        } else {
            echo json_encode(
                array(
                    'st' => '0'
                )
            );
        }
    }

    public function statistik_bulanan_izin_keluar()
    {
        session_write_close();
        $data = $this->model->statistik_bulanan('register_izin_keluar')->result_array();
        echo json_encode($data);
    }

    public function statistik_bulanan_izin_diklat()
    {
        session_write_close();
        $data = $this->model->statistik_bulanan('register_izin_diklat')->result_array();
        echo json_encode($data);
    }

    public function statistik_bulanan_cuti()
    {
        session_write_close();
        $data = $this->model->statistik_bulanan('register_cuti')->result_array();
        echo json_encode($data);
    }

    public function chart_izin_keluar()
    {
        session_write_close();
        $data = $this->model->get_izin_keluar_statistik();
        echo json_encode($data);
    }

    public function chart_izin_diklat()
    {
        session_write_close();
        $data = $this->model->get_izin_diklat_statistik();
        echo json_encode($data);
    }

    public function chart_cuti()
    {
        session_write_close();
        $data = $this->model->get_cuti_statistik();
        echo json_encode($data);
    }

    public function ambil_permohonan_nomor()
    {
        session_write_close();
        $req_nomor = $this->model->cuti_legalisasi_data()->result_array();
        echo json_encode($req_nomor);
    }

    public function ambil_permohonan_dokumen()
    {
        session_write_close();
        $req_nomor = $this->model->get_seleksi('register_izin_diklat', 'status_permohonan', '1')->result_array();
        echo json_encode($req_nomor);
    }

    public function ambil_permohonan_izin_keluar()
    {
        session_write_close();
        $req_izin = $this->model->get_count_seleksi_array('register_izin_keluar', ['jab_tujuan' => $this->session->userdata('jab_id'), 'status' => '0']);
        echo json_encode(array('count' => $req_izin));
    }

    public function ambil_permohonan_izin_diklat()
    {
        session_write_close();
        $req_izin = $this->model->get_count_seleksi_array('register_izin_diklat', ['tujuan_permohonan' => $this->session->userdata('jab_id'), 'status_permohonan' => '0']);
        echo json_encode(array('count' => $req_izin));
    }

    public function ambil_permohonan_cuti_atasan()
    {
        session_write_close();
        $req_cuti = $this->model->get_count_seleksi_array('register_cuti', ['id_validator' => $this->session->userdata('jab_id'), 'status_validator' => '0']);
        echo json_encode(array('count' => $req_cuti));
    }

    public function ambil_permohonan_cuti_ppk()
    {
        session_write_close();
        $req_cuti = $this->model->get_count_seleksi_array('register_cuti', ['id_ppk' => $this->session->userdata('jab_id'), 'status_ppk' => '0']);
        echo json_encode(array('count' => $req_cuti));
    }
}