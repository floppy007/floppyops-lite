#!/usr/bin/python3
"""Tests for may_have_second_factor() in helpers/pam_auth.py.

    python3 tests/pam-auth.test.py

Uses a temporary stand-in for /etc/pve; no PAM and no PVE needed.
"""

import importlib.util
import os
import shutil
import sys
import tempfile
import types

sys.dont_write_bytecode = True
sys.modules.setdefault('pam', types.ModuleType('pam'))
REPO = os.path.dirname(os.path.dirname(os.path.realpath(__file__)))
spec = importlib.util.spec_from_file_location('pam_auth', os.path.join(REPO, 'helpers', 'pam_auth.py'))
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)

USER = 'user:root@pam:1:0:::root@localhost:::\n'
OLD_KEY = 'user:root@pam:1:0:::::ABCDEFGH234567:\n'
TOTP = '{"users":{"root@pam":{"totp":[{"info":{"id":"a","description":"x","created":1},"entry":"otpauth://"}]}}}'
CASES = [
    ('no PVE on this host', None, None, 'root', False),
    ('PVE without any factor (no tfa.cfg)', USER, None, 'root', False),
    ('empty tfa.cfg', USER, '', 'root', False),
    ('tfa.cfg without users', USER, '{}', 'root', False),
    ('factor of this user', USER, TOTP, 'root', True),
    ('factor of another user only', USER, TOTP, 'bob', False),
    ('user of the same name in another realm', USER, TOTP.replace('root@pam', 'root@pve'), 'root', False),
    ('empty entry of this user', USER, '{"users":{"root@pam":{}}}', 'root', False),
    ('old key in user.cfg', OLD_KEY, None, 'root', True),
    ('tfa.cfg not readable as JSON', USER, 'root@pam:oath:abc', 'root', True),
    ('/etc/pve empty (cluster file system down)', '', None, 'root', True),
    ('user.cfg missing, no factor', '-', '{}', 'bob', False),
    ('user.cfg missing, factor in tfa.cfg', '-', TOTP, 'root', True),
]
bad = 0
for name, user_cfg, tfa, user, want in CASES:
    tmp = tempfile.mkdtemp()
    try:
        pve = os.path.join(tmp, 'pve')
        if user_cfg is not None:
            os.mkdir(pve)
        if user_cfg:
            os.mkdir(os.path.join(pve, 'priv'))
            if user_cfg != '-':
                with open(os.path.join(pve, 'user.cfg'), 'w') as fh:
                    fh.write(user_cfg)
            if tfa is not None:
                with open(os.path.join(pve, 'priv', 'tfa.cfg'), 'w') as fh:
                    fh.write(tfa)
        got = mod.may_have_second_factor(user, pve)
    finally:
        shutil.rmtree(tmp)
    bad += got is not want
    print(('  ok    ' if got is want else '  FAIL  ') + name)
print('\n%d ok, %d fehlgeschlagen' % (len(CASES) - bad, bad))
sys.exit(1 if bad else 0)
