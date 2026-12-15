<?php
/**
 * FPDF_Protection - Protección y cifrado RC4-128 (PDF 1.4, Revisión 3) para FPDF 1.9.
 * Permite restringir edición, modificación, anotaciones, copia y ensamblado
 * manteniendo la apertura libre (sin contraseña de usuario) y la impresión.
 */
require_once(__DIR__ . '/fpdf.php');

class FPDF_Protection extends FPDF
{
    protected $encrypted = false;
    protected $Uvalue = '';
    protected $Ovalue = '';
    protected $Pvalue = 0;
    protected $enc_obj_id = 0;
    protected $encryption_key = '';
    protected $file_id = '';
    protected $file_id_hex = '';
    protected $padding = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /**
     * Activa la protección del documento PDF mediante cifrado estándar RC4-128.
     *
     * @param array       $permissions Lista de permisos permitidos: 'print', 'print-high', 'modify', 'copy', 'annot-forms', 'fill-forms', 'extract', 'assemble'
     * @param string      $user_pass   Contraseña de apertura (vacía '' para abrir sin pedir clave)
     * @param string|null $owner_pass  Contraseña de propietario (si es null se genera una aleatoria segura)
     */
    public function SetProtection($permissions = array(), $user_pass = '', $owner_pass = null)
    {
        $options = array(
            'print'       => 4,
            'modify'      => 8,
            'copy'        => 16,
            'annot-forms' => 32,
            'fill-forms'  => 256,
            'extract'     => 512,
            'assemble'    => 1024,
            'print-high'  => 2048
        );

        // Bits reservados según ISO 32000-1 (0xFFFFF0C0 en complemento a 2 de 32 bits = -3904)
        $protection = -3904;
        $applied = array();
        foreach ($permissions as $permission) {
            if (!isset($options[$permission])) {
                $this->Error('Incorrect permission: ' . $permission);
            }
            if (!isset($applied[$permission])) {
                $protection += $options[$permission];
                $applied[$permission] = true;
            }
        }

        if ($owner_pass === null || $owner_pass === '') {
            if (function_exists('random_bytes')) {
                $owner_pass = bin2hex(random_bytes(16));
            } else {
                $owner_pass = md5(uniqid((string)mt_rand(), true));
            }
        }

        $this->encrypted = true;
        if (version_compare($this->PDFVersion, '1.4', '<')) {
            $this->PDFVersion = '1.4';
        }

        if (function_exists('random_bytes')) {
            $this->file_id = random_bytes(16);
        } else {
            $this->file_id = md5(uniqid((string)mt_rand(), true) . microtime(true), true);
        }
        $this->file_id_hex = bin2hex($this->file_id);

        $this->_generateencryptionkey($user_pass, $owner_pass, $protection);
    }

    protected function _putstream($data)
    {
        if ($this->encrypted) {
            $data = $this->_RC4($this->_objectkey($this->n), $data);
        }
        parent::_putstream($data);
    }

    protected function _textstring($s)
    {
        if (!$this->_isascii($s)) {
            $s = $this->_UTF8toUTF16($s);
        }
        if ($this->encrypted) {
            $s = $this->_RC4($this->_objectkey($this->n), $s);
        }
        return '(' . $this->_escape($s) . ')';
    }

    protected function _objectkey($n)
    {
        $objBytes = substr(pack('V', $n), 0, 3) . "\x00\x00";
        return md5($this->encryption_key . $objBytes, true);
    }

    protected function _putresources()
    {
        parent::_putresources();
        if ($this->encrypted) {
            $this->_newobj();
            $this->enc_obj_id = $this->n;
            $this->_put('<<');
            $this->_putencryption();
            $this->_put('>>');
            $this->_put('endobj');
        }
    }

    protected function _putencryption()
    {
        $this->_put('/Filter /Standard');
        $this->_put('/V 2');
        $this->_put('/R 3');
        $this->_put('/Length 128');
        $this->_put('/O (' . $this->_escape($this->Ovalue) . ')');
        $this->_put('/U (' . $this->_escape($this->Uvalue) . ')');
        $this->_put('/P ' . $this->Pvalue);
    }

    protected function _puttrailer()
    {
        parent::_puttrailer();
        if ($this->encrypted) {
            $this->_put('/Encrypt ' . $this->enc_obj_id . ' 0 R');
            $this->_put('/ID [<' . $this->file_id_hex . '><' . $this->file_id_hex . '>]');
        }
    }

    protected function _RC4($key, $data)
    {
        static $last_key = '';
        static $last_state = null;

        if ($key !== $last_key) {
            $k = str_repeat($key, intval(256 / strlen($key)) + 1);
            $state = range(0, 255);
            $j = 0;
            for ($i = 0; $i < 256; $i++) {
                $t = $state[$i];
                $j = ($j + $t + ord($k[$i])) & 0xFF;
                $state[$i] = $state[$j];
                $state[$j] = $t;
            }
            $last_key = $key;
            $last_state = $state;
        } else {
            $state = $last_state;
        }

        $len = strlen($data);
        $a = 0;
        $b = 0;
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $a = ($a + 1) & 0xFF;
            $t = $state[$a];
            $b = ($b + $t) & 0xFF;
            $state[$a] = $state[$b];
            $state[$b] = $t;
            $c = $state[($state[$a] + $state[$b]) & 0xFF];
            $out .= chr(ord($data[$i]) ^ $c);
        }
        return $out;
    }

    protected function _Ovalue($user_pass, $owner_pass)
    {
        $tmp = md5($owner_pass, true);
        for ($i = 0; $i < 50; $i++) {
            $tmp = md5($tmp, true);
        }
        $key = substr($tmp, 0, 16);
        $o = $this->_RC4($key, $user_pass);
        for ($i = 1; $i <= 19; $i++) {
            $newkey = '';
            for ($j = 0; $j < 16; $j++) {
                $newkey .= chr(ord($key[$j]) ^ $i);
            }
            $o = $this->_RC4($newkey, $o);
        }
        return $o;
    }

    protected function _Uvalue()
    {
        $hash = md5($this->padding . $this->file_id, true);
        $u = $this->_RC4($this->encryption_key, $hash);
        for ($i = 1; $i <= 19; $i++) {
            $newkey = '';
            for ($j = 0; $j < 16; $j++) {
                $newkey .= chr(ord($this->encryption_key[$j]) ^ $i);
            }
            $u = $this->_RC4($newkey, $u);
        }
        return $u . str_repeat("\x00", 16);
    }

    protected function _generateencryptionkey($user_pass, $owner_pass, $protection)
    {
        $user_pass = substr($user_pass . $this->padding, 0, 32);
        $owner_pass = substr($owner_pass . $this->padding, 0, 32);

        $this->Ovalue = $this->_Ovalue($user_pass, $owner_pass);
        $this->Pvalue = $protection;

        $tmp = md5($user_pass . $this->Ovalue . pack('V', $protection) . $this->file_id, true);
        for ($i = 0; $i < 50; $i++) {
            $tmp = md5(substr($tmp, 0, 16), true);
        }
        $this->encryption_key = substr($tmp, 0, 16);
        $this->Uvalue = $this->_Uvalue();
    }
}
?>
