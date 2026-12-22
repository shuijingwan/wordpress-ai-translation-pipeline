#!/usr/bin/env python3
"""Run the real WordPress HTTP API against an isolated loopback TLS server."""

import http.server
import pathlib
import socket
import ssl
import subprocess
import sys
import tempfile
import threading


def main():
    php, fixture = sys.argv[1:]
    test = pathlib.Path(__file__).with_suffix('.php')
    languages = ('zh', 'en', 'ja', 'de')
    hosts = [f'{language}.swq-p0.test' for language in languages]
    requests = []

    class Handler(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            host = self.headers['Host']
            requests.append((host, self.connection.server_name, self.path))
            if self.path == '/drop':
                self.connection.shutdown(socket.SHUT_RDWR)
                self.connection.close()
                return
            if self.path == '/redirect':
                self.send_response(302)
                self.send_header('Location', f'https://{host}/redirect-target')
                self.end_headers()
                return
            canonical = f'https://{host}{self.path}'
            if self.path == '/canonical-mismatch':
                canonical += '-wrong'
            body = f'<html><head><link rel="canonical" href="{canonical}"></head></html>'.encode()
            self.send_response(503 if self.path == '/unavailable' else 200)
            self.send_header('Content-Type', 'text/html')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def log_message(self, *_):
            pass

    class Server(http.server.ThreadingHTTPServer):
        def handle_error(self, request, client_address):
            if not isinstance(sys.exc_info()[1], ConnectionResetError):
                super().handle_error(request, client_address)

    with tempfile.TemporaryDirectory(prefix='swq-origin-tls-') as directory:
        cert = pathlib.Path(directory) / 'fixture.pem'
        key = pathlib.Path(directory) / 'fixture-key.pem'
        subprocess.run([
            'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
            '-subj', '/CN=zh.swq-p0.test', '-days', '1',
            '-addext', 'subjectAltName=' + ','.join(f'DNS:{host}' for host in hosts),
            '-keyout', str(key), '-out', str(cert),
        ], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        server = Server(('127.0.0.1', 0), Handler)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cert, key)
        context.set_servername_callback(lambda connection, name, _: setattr(connection, 'server_name', name))
        server.socket = context.wrap_socket(server.socket, server_side=True)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            # Reserve a second local port without listening to exercise a real refused connection.
            with socket.socket() as unavailable:
                unavailable.bind(('127.0.0.1', 0))
                subprocess.run([php, str(test), fixture, str(server.server_port), str(cert), str(unavailable.getsockname()[1])], check=True)
        finally:
            server.shutdown()
            server.server_close()
            thread.join()
    for host in hosts:
        assert (f'{host}:{server.server_port}', host, '/ok') in requests, f'Host/SNI not retained for {host}'
        print(f'PASS real TLS Host and SNI retained for {host}')
    assert all(host == f'{sni}:{server.server_port}' for host, sni, _ in requests)
    assert not any(path in ('/redirect-target', '/untrusted', '/synthetic', '/ordinary') for _, _, path in requests)
    assert sum(path == '/nested' for _, _, path in requests) == 1
    print('PASS rejected TLS, redirect and unrelated requests never reach the application; nested verification reaches it once')


if __name__ == '__main__':
    main()
