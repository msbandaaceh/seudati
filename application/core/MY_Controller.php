<?php

class MY_Controller extends CI_Controller
{
    private $jwt_key;

    public function __construct()
    {
        parent::__construct();
        $this->jwt_key = $this->config->item('jwt_key'); // inisialisasi di sini
        $cookie_domain = $this->config->item('cookie_domain');
        $sso_server = $this->config->item('sso_server');

        $this->load->model('Model', 'model');

        if (!$this->session->userdata('logged_in')) {
            $token = $this->input->cookie('sso_token');
            if ($token) {
                $this->cek_token($token);
            } else {
                $this->session->sess_destroy();
                $redirect_url = current_url();
                setcookie('redirect_to', urlencode($redirect_url), time() + 300, "/", $cookie_domain);
                redirect($sso_server . 'login');
            }
        } elseif (!$this->session->userdata('userid')) {
            // Session ada (logged_in=TRUE) tapi data user belum lengkap.
            // Bisa terjadi bila refresh SSO gagal / revoke paksa meninggalkan
            // session separuh. Isi ulang dari introspect SSO; bila token
            // tidak valid, biarkan _sso_enter_session / _sso_forced_logout
            // (dipanggil cek_token) mengambil alih.
            $token = $this->input->cookie('sso_token');
            if ($token) {
                $this->cek_token($token);
            }
        }

        # Cek Data Pengguna dan Periksa apakah user login sebagai plh/plt atau bukan
        if (!$this->session->userdata('id_grup') || !$this->session->userdata('masa_kerja')) {
            if (!$this->session->userdata('status_plh')) {
                if (!$this->session->userdata('status_plt')) {
                    $params = [
                        'tabel' => 'v_pegawai',
                        'kolom_seleksi' => 'id',
                        'seleksi' => $this->session->userdata("pegawai_id")
                    ];

                    $result = $this->apihelper->get('apiclient/get_data_seleksi', $params);

                    if ($result['status_code'] === 200 && $result['response']['status'] === 'success') {
                        $user_data = $result['response']['data'][0];
                        $this->session->set_userdata('id_grup', $user_data['id_grup']);

                        $hari = $this->tanggalhelper->getSelisihHari($user_data['tmt'], date('Y-m-d'));
                        $masa_kerja_tahun = $this->tanggalhelper->konversiMasaKerjaTahun($hari);
                        $this->session->set_userdata('masa_kerja', $masa_kerja_tahun);
                        $this->session->set_userdata('jk', $user_data['jk']);
                        $this->session->set_userdata('jabatan', $user_data['nama_jabatan']);
                        $this->session->set_userdata('pangkat_id', $user_data['gol_id']);
                    }
                } else {
                    $params = [
                        'tabel' => 'v_plh',
                        'kolom_seleksi' => 'plh_id_jabatan',
                        'seleksi' => $this->session->userdata("jab_id")
                    ];

                    $result = $this->apihelper->get('apiclient/get_data_seleksi', $params);
                    if ($result['status_code'] === 200 && $result['response']['status'] === 'success') {
                        $user_data = $result['response']['data'][0];
                        $this->session->set_userdata('pegawai_id', $user_data['pegawai_id']);
                    }
                }
            } else {
                $params = [
                    'tabel' => 'v_plh',
                    'kolom_seleksi' => 'plh_id_jabatan',
                    'seleksi' => $this->session->userdata("jab_id")
                ];

                $result = $this->apihelper->get('apiclient/get_data_seleksi', $params);
                if ($result['status_code'] === 200 && $result['response']['status'] === 'success') {
                    $user_data = $result['response']['data'][0];
                    $this->session->set_userdata('pegawai_id', $user_data['pegawai_id']);
                }
            }
        }

        # Cek Data Aplikasi Ini
        if (!$this->session->userdata('peran')) {
            $this->model->cek_aplikasi($this->config->item('id_app'));

            #Cek peran pegawai
            if (in_array($this->session->userdata('role'), ['super', 'validator_kepeg_satker', 'admin_satker'])) {
                $this->session->set_userdata('peran', 'admin');
            } else {
                $query = $this->model->get_seleksi2('peran', 'userid', $this->session->userdata('userid'), 'hapus', '0');
                if ($query->num_rows() > 0) {
                    $this->session->set_userdata('peran', $query->row()->role);
                } else {
                    $this->session->set_userdata('peran', '');
                }
            }
        }

        $this->session->set_userdata('logged_in', TRUE);
        session_write_close();
    }

    private function cek_token($token)
    {
        $result = $this->apihelper->introspect('api/cek_token', $token);
        $data = is_array($result['response']) ? $result['response'] : [];

        if (is_array($data) && $data['status'] == 'success') {
            $this->_sso_enter_session($data['user']);
            return;
        }

        // Token gagal. Tier 2: bedakan penyebab.
        $status = is_array($data) ? ($data['status'] ?? '') : '';

        if ($status == 'failed') {
            $this->_sso_try_refresh();
            return;
        }

        if ($status == 'revoked' || $status == 'blocked') {
            $this->_sso_forced_logout();
            return;
        }

        $this->_sso_goto_login();
    }

    private function _sso_enter_session($user)
    {
        $needRedirect = !$this->session->userdata('userid')
            || $this->session->userdata('userid') != $user['userid'];

        $this->session->set_userdata([
            'logged_in' => TRUE,
            'userid' => $user['userid'],
            'status_plh' => $user['status_plh'],
            'status_plt' => $user['status_plt']
        ]);

        // Redirect hanya saat first-time masuk dari SSO (userid belum ada di
        // session, atau berganti setelah refresh/revoke). Bila session sudah
        // valid dan hanya perlu diisi ulang (mis. setelah refresh token
        // sukses, atau session separuh), jangan paksa 302 — biarkan request
        // asli berlanjut, tidak ada kehilangan state, dan tidak ada
        // double-fetch.
        if ($needRedirect) {
            redirect(current_url());
        }
    }

    private function _sso_try_refresh()
    {
        $refreshCookie = $this->input->cookie('sso_refresh_token');
        if (empty($refreshCookie)) {
            $this->_sso_goto_login();
            return;
        }

        $res = $this->apihelper->refresh($refreshCookie);
        $resp = $res['response'];

        if (is_array($resp) && $resp['status'] == 'success' && !empty($resp['access'])) {
            $this->_set_sso_cookies($resp);
            $retry = $this->apihelper->introspect('api/cek_token', $resp['access']);
            $data = is_array($retry['response']) ? $retry['response'] : [];
            if (is_array($data) && $data['status'] == 'success') {
                $this->_sso_enter_session($data['user']);
                return;
            }
        }

        $this->_sso_forced_logout();
    }

    private function _sso_forced_logout()
    {
        $userid = $this->session->userdata('userid');
        if ($userid) {
            $this->apihelper->revoke($userid, 'logout');
        }
        $this->session->sess_destroy();
        $this->_clear_sso_cookies();
        $this->_sso_goto_login();
    }

    private function _sso_goto_login()
    {
        $sso_server = $this->config->item('sso_server');
        $redirect_url = current_url();
        setcookie('redirect_to', urlencode($redirect_url), time() + 300, '/', $this->config->item('cookie_domain'));
        redirect($sso_server . 'login');
    }

    private function _set_sso_cookies($resp)
    {
        $cookie_domain = $this->config->item('cookie_domain');
        $accessExp = isset($resp['expires_in']) ? (int) $resp['expires_in'] : 900;
        setcookie('sso_token', $resp['access'], [
            'expires' => time() + $accessExp, 'path' => '/', 'domain' => $cookie_domain,
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        setcookie('sso_refresh_token', $resp['refresh'], [
            'expires' => time() + 86400 * 8, 'path' => '/', 'domain' => $cookie_domain,
            'httponly' => true, 'samesite' => 'Strict',
        ]);
    }

    private function _clear_sso_cookies()
    {
        $cookie_domain = $this->config->item('cookie_domain');
        setcookie('sso_token', '', time() - 300, '/', $cookie_domain);
        setcookie('sso_refresh_token', '', time() - 300, '/', $cookie_domain);
    }

    private function get_config_value($seleksi)
    {
        $params = [
            'tabel' => 'sys_config',
            'kolom_seleksi' => 'id',
            'seleksi' => $seleksi
        ];

        $result = $this->apihelper->get('apiclient/get_data_seleksi', $params);

        if ($result['status_code'] === 200 && $result['response']['status'] === 'success') {
            $user_data = $result['response']['data'][0];
            return $user_data['value'];
        }
    }
}