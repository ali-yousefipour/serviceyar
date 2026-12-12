"""Exercise FTPS trust configuration and the no-credentials-before-TLS boundary."""
import importlib.util
import os
import ssl
import unittest
from unittest.mock import Mock, patch
from pathlib import Path

spec = importlib.util.spec_from_file_location('deploy', Path(__file__).resolve().parents[1] / 'tools/deploy_serviceyar.py')
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)


class FTPS(unittest.TestCase):
    def setUp(self):
        self.environment = patch.dict(os.environ, {'FTP_HOST':'ftp.example.test','FTP_USER':'test-user','FTP_PASS':'test-password','FTP_TLS_CA_PEM':'','FTP_TLS_SERVER_NAME':''})
        self.environment.start()
        self.addCleanup(self.environment.stop)

    def test_default_system_trust_and_hostname_validation(self):
        context = deploy.ftps_context()
        self.assertTrue(context.check_hostname)
        self.assertEqual(context.verify_mode, ssl.CERT_REQUIRED)

    def test_operator_certificate_extends_system_trust(self):
        context = Mock()
        with patch.dict(os.environ, {'FTP_TLS_CA_PEM':'operator-approved-pem'}), patch.object(deploy.ssl, 'create_default_context', return_value=context):
            self.assertIs(deploy.ftps_context(), context)
        context.load_verify_locations.assert_called_once_with(cadata='operator-approved-pem')

    def test_bad_certificate_configuration_is_rejected(self):
        with patch.dict(os.environ, {'FTP_TLS_CA_PEM':'not a certificate'}):
            with self.assertRaises(ssl.SSLError):
                deploy.ftps_context()

    def test_sni_used_on_initial_connection_and_reconnect(self):
        connection = Mock()
        with patch.dict(os.environ, {'FTP_TLS_SERVER_NAME':'server.example.test'}):
            for _ in range(2):
                deploy.connect_ftps(connection)
                self.assertEqual(connection.host, 'server.example.test')
        self.assertEqual([call[0] for call in connection.mock_calls], ['connect','auth','login','prot_p'] * 2)

    def test_failed_auth_never_sends_login_or_opens_data_channel(self):
        connection = Mock()
        connection.auth.side_effect = ssl.SSLCertVerificationError('untrusted certificate')
        with self.assertRaisesRegex(RuntimeError, 'before login'):
            deploy.connect_ftps(connection)
        connection.login.assert_not_called()
        connection.prot_p.assert_not_called()
        connection.close.assert_called_once()

    def test_invalid_sni_rejected_before_credentials(self):
        connection = Mock()
        with patch.dict(os.environ, {'FTP_TLS_SERVER_NAME':'https://server.example.test:21'}):
            with self.assertRaises(ValueError):
                deploy.connect_ftps(connection)
        connection.auth.assert_not_called()
        connection.login.assert_not_called()


if __name__ == '__main__':
    unittest.main()
