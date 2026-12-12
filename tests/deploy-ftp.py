"""Exercise the hosting FTP connection and checksum reconnect path."""
import hashlib
import importlib.util
import os
import unittest
from pathlib import Path
from unittest.mock import Mock, call, patch

spec = importlib.util.spec_from_file_location(
    'deploy', Path(__file__).resolve().parents[1] / 'tools/deploy_serviceyar.py'
)
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)


class FTPDeployment(unittest.TestCase):
    def setUp(self):
        self.environment = patch.dict(os.environ, {
            'FTP_HOST': '764087177.cloudylink.com',
            'FTP_USER': 'test-user',
            'FTP_PASS': 'test-password',
        })
        self.environment.start()
        self.addCleanup(self.environment.stop)

    def test_connects_to_provider_host_on_port_21_then_logs_in(self):
        connection = Mock()

        deploy.connect_ftp(connection)

        self.assertEqual(connection.mock_calls[:2], [
            call.connect('764087177.cloudylink.com', 21),
            call.login('test-user', 'test-password'),
        ])
        connection.auth.assert_not_called()
        connection.prot_p.assert_not_called()

    def test_checksum_retry_reconnects_with_the_same_ftp_transport(self):
        body = b'published content'
        connection = Mock()

        attempts = 0

        def verify_once(_command, callback, **_kwargs):
            nonlocal attempts
            attempts += 1
            if attempts == 1:
                raise ConnectionError('interrupted')
            callback(body)

        connection.retrbinary.side_effect = verify_once
        with patch.object(deploy.time, 'sleep'):
            deploy.verify(connection, hashlib.sha256(body).hexdigest(), '/asset.js')

        self.assertEqual(connection.connect.call_args_list, [
            call('764087177.cloudylink.com', 21),
        ])
        self.assertEqual(connection.login.call_args_list, [
            call('test-user', 'test-password'),
        ])
        connection.close.assert_called_once()


if __name__ == '__main__':
    unittest.main()
