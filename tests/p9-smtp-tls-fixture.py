#!/usr/bin/env python3
"""Real PHPMailer with a local TLS SMTP service; no external access or real auth."""
import base64
import pathlib
import socket
import ssl
import subprocess
import sys
import tempfile
import threading

ROOT = pathlib.Path(__file__).resolve().parent.parent
DUMMY = b'local-fixture-only-password'
ADDRESS = b'admin@shuijingwanwq.com'


def command(args):
    subprocess.run(args, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)


def create_certificates(directory):
    ca = directory / 'ca.pem'
    key = directory / 'ca.key'
    leaf = directory / 'server.pem'
    leaf_key = directory / 'server.key'
    csr = directory / 'server.csr'
    extensions = directory / 'server.ext'
    extensions.write_text('subjectAltName=DNS:smtp.exmail.qq.com\nextendedKeyUsage=serverAuth\n')
    command(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=P9 Local Fixture CA', '-keyout', str(key), '-out', str(ca)])
    command(['openssl', 'req', '-newkey', 'rsa:2048', '-nodes', '-subj', '/CN=smtp.exmail.qq.com', '-keyout', str(leaf_key), '-out', str(csr)])
    command(['openssl', 'x509', '-req', '-days', '1', '-in', str(csr), '-CA', str(ca), '-CAkey', str(key), '-CAcreateserial', '-extfile', str(extensions), '-out', str(leaf)])
    return ca, leaf, leaf_key


def server(listener, context, case, result):
    """Only record protocol milestones. Never record authentication bytes."""
    try:
        client, _ = listener.accept()
        with client:
            client.settimeout(15)
            try:
                tls = context.wrap_socket(client, server_side=True)
            except ssl.SSLError:
                result['tls_rejected'] = True
                return
            with tls, tls.makefile('rwb') as stream:
                def respond(line):
                    stream.write(line + b'\r\n')
                    stream.flush()
                result['tls'] = tls.version()
                respond(b'220 localhost fixture')
                while True:
                    line = stream.readline(65536).strip()
                    if not line:
                        break
                    verb = line.split(b' ', 1)[0].upper()
                    if verb == b'EHLO':
                        respond(b'250-localhost')
                        respond(b'250 AUTH LOGIN')
                    elif verb == b'AUTH':
                        result['auth'] = True
                        respond(b'334 VXNlcm5hbWU6')
                        user = base64.b64decode(stream.readline().strip(), validate=True)
                        respond(b'334 UGFzc3dvcmQ6')
                        password = base64.b64decode(stream.readline().strip(), validate=True)
                        result['auth_identity_match'] = user == ADDRESS and password == DUMMY
                        respond(b'535 5.7.8 fixture rejected' if case == 'rejected' else b'235 2.7.0 fixture accepted')
                    elif verb == b'MAIL':
                        result['from_match'] = ADDRESS in line
                        respond(b'250 ok')
                    elif verb == b'RCPT':
                        result['to_match'] = ADDRESS in line
                        respond(b'250 ok')
                    elif verb == b'DATA':
                        respond(b'354 end with dot')
                        data = []
                        while True:
                            part = stream.readline(65536)
                            if not part or part.strip() == b'.':
                                break
                            data.append(part)
                        result['message'] = b'Subject: P9 local fixture' in b''.join(data) and b'Local TLS fixture only' in b''.join(data)
                        respond(b'250 2.0.0 queued as local-fixture')
                    elif verb == b'QUIT':
                        respond(b'221 bye')
                        break
                    else:
                        respond(b'250 ok')
    except (OSError, ValueError) as error:
        result['error_type'] = type(error).__name__
    finally:
        listener.close()


def run_case(case, directory, php, fixture, ca, leaf, key, credential):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(leaf, key)
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.bind(('127.0.0.1', 0))
    listener.listen(1)
    listener.settimeout(20)
    port = listener.getsockname()[1]
    result = {}
    thread = threading.Thread(target=server, args=(listener, context, case, result), daemon=True)
    thread.start()
    subprocess.run([php, str(ROOT / 'tests/p9-smtp-transport-test.php'), str(fixture), case, str(port), str(ca), str(credential)], check=True, timeout=25)
    thread.join(20)
    if thread.is_alive():
        raise RuntimeError('fixture did not finish')
    if case == 'accepted':
        assert result.get('tls') and all(result.get(k) for k in ('auth_identity_match', 'from_match', 'to_match', 'message')), result
    elif case == 'rejected':
        assert result.get('auth_identity_match') and not result.get('message') and not result.get('from_match'), result
    else:
        # TLS 1.3 can finish the server-side handshake before the client
        # rejects the hostname and closes its socket. In either case the
        # actual PHP send must fail before AUTH or DATA.
        assert (result.get('tls_rejected') or result.get('tls')) and not result.get('auth') and not result.get('message'), result
    print('PASS fixture', case, result, flush=True)


def main():
    if len(sys.argv) != 3:
        raise SystemExit('usage: tests/p9-smtp-tls-fixture.py <local PHP> <disposable WP source>')
    php, fixture = sys.argv[1], pathlib.Path(sys.argv[2]).resolve()
    with tempfile.TemporaryDirectory(prefix='p9-smtp-tls-', dir=ROOT / 'tmp') as tmp:
        directory = pathlib.Path(tmp)
        directory.chmod(0o700)
        credential = directory / 'smtp-password'
        credential.write_bytes(DUMMY)
        credential.chmod(0o600)
        ca, leaf, key = create_certificates(directory)
        for case in ('accepted', 'untrusted', 'wrong-host', 'rejected'):
            run_case(case, directory, php, fixture, ca, leaf, key, credential)
    print('PASS all loopback TLS SMTP tests; no external messages or credentials')


if __name__ == '__main__':
    main()
