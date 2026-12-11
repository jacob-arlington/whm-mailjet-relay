from pathlib import Path
import sys

auth = r'''
# MAILJET-RELAY-AUTH
mailjet_relay_plain:
  driver = plaintext
  public_name = PLAIN
  client_condition = ${if and{{match_domain{$host}{in-v3.mailjet.com : in.mailjet.com}}{def:tls_out_cipher}}{yes}{no}}
  hide client_send = ^${lookup{_key}lsearch{/var/cpanel/mailjet-relay/routes}{$value}fail}^${lookup{_secret}lsearch{/var/cpanel/mailjet-relay/routes}{$value}fail}

'''
router = r'''
# MAILJET-RELAY-ROUTER
mailjet_relay_router:
  driver = manualroute
  domains = ! +local_domains
  condition = ${lookup{$sender_address_domain}lsearch{/var/cpanel/mailjet-relay/routes}{${if eq{$value}{enabled}{yes}{no}}}{no}}
  transport = mailjet_relay_smtp
  route_list = * in-v3.mailjet.com
  no_more

'''
transport = r'''
# MAILJET-RELAY-TRANSPORT
mailjet_relay_smtp:
  driver = smtp
  port = 587
  hosts_require_auth = *
  hosts_require_tls = *
  tls_verify_hosts = *
  tls_verify_cert_hostnames = *
  tls_verify_certificates = system

'''
source, output = map(Path, sys.argv[1:])
data = source.read_text()
if 'MAILJET-RELAY-' in data:
    sys.exit('Mailjet relay configuration already present.')
for anchor, block in [
    ('#SMTP2GO-AUTH-BEGIN\n', auth),
    ('#SMTP2GO-PREROUTERS-BEGIN\n', router),
    ('#SMTP2GO-TRANSPORTSTART-BEGIN\n', transport),
]:
    if data.count(anchor) != 1:
        sys.exit(f'Expected one anchor {anchor.strip()}')
    data = data.replace(anchor, block + anchor)
anchor = 'sendbysmarthosts:\n'
if data.count(anchor) != 1:
    sys.exit('Expected one SMTP2GO authenticator.')
data = data.replace(anchor, anchor + '  client_condition = ${if match_domain{$host}{in-v3.mailjet.com : in.mailjet.com}{no}{yes}}\n')
with output.open('x') as handle:
    handle.write(data)
