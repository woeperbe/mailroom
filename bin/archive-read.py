#!/usr/bin/env python3
"""archive-read.py - read the Mailroom mail archive for the admin panel (run as root by mailroomctl).

  archive-read.py list [N]     JSON: the newest N (max 1000) messages waiting for the next backup
  archive-read.py view NAME    JSON: headers, readable text and the start of the source of one message
  archive-read.py get NAME     the message file, base64 encoded (for downloading)
  archive-read.py delete NAME  remove one message from the archive folder (it will not be in the next zip)
"""
import base64, email, html, json, os, re, sys
from email import policy

BASE = '/var/lib/mailroom/archive'
NAME_RE = re.compile(r'^[0-9]{8}-[0-9]{6}-[A-Za-z0-9]{1,40}-[0-9]{1,10}\.eml$')
HEAD_BYTES = 64 * 1024          # enough to read the headers for the list
RAW_SHOW = 200 * 1024           # source shown on the view page
TEXT_MAX = 100 * 1000           # readable text shown on the view page


def files():
    """(path, where) for every saved message: spool = waiting, pending = moved aside by a failed backup"""
    out = []
    spool = os.path.join(BASE, 'spool')
    if os.path.isdir(spool):
        for n in os.listdir(spool):
            if NAME_RE.match(n):
                out.append((os.path.join(spool, n), 'waiting'))
    pend = os.path.join(BASE, 'pending')
    if os.path.isdir(pend):
        for b in os.listdir(pend):
            d = os.path.join(pend, b)
            if os.path.isdir(d) and not os.path.islink(d):
                for n in os.listdir(d):
                    if NAME_RE.match(n):
                        out.append((os.path.join(d, n), 'from a failed backup'))
    return out


def find(name):
    if not NAME_RE.match(name):
        sys.exit('invalid message name')
    for p, _ in files():
        if os.path.basename(p) == name and os.path.isfile(p) and not os.path.islink(p):
            return p
    sys.exit('message not found (maybe the backup has just zipped it)')


def hdr(msg, k):
    try:
        v = msg.get(k)
        return re.sub(r'\s+', ' ', str(v)).strip()[:300] if v is not None else ''
    except Exception:
        return ''


def html_to_text(s):
    s = re.sub(r'(?is)<(script|style|head)\b.*?</\1>', ' ', s)
    s = re.sub(r'(?i)<br\s*/?>|</p>|</div>|</tr>|</li>|</h[1-6]>', '\n', s)
    s = re.sub(r'<[^>]+>', ' ', s)
    s = html.unescape(s)
    s = re.sub(r'[ \t\xa0]+', ' ', s)
    s = '\n'.join(line.strip() for line in s.split('\n'))
    return re.sub(r'\n{3,}', '\n\n', s).strip()


def cmd_list(n):
    items = []
    for p, where in files():
        try:
            st = os.stat(p)
            with open(p, 'rb') as f:
                msg = email.message_from_bytes(f.read(HEAD_BYTES), policy=policy.default)
        except Exception:
            continue
        items.append({'name': os.path.basename(p), 'where': where, 'size': st.st_size, 'mtime': int(st.st_mtime),
                      'from': hdr(msg, 'From'), 'to': hdr(msg, 'To'), 'subject': hdr(msg, 'Subject')})
    items.sort(key=lambda x: x['name'], reverse=True)
    print(json.dumps({'total': len(items), 'items': items[:n]}))


def cmd_view(name):
    p = find(name)
    with open(p, 'rb') as f:
        raw = f.read()
    msg = email.message_from_bytes(raw, policy=policy.default)
    text, kind = '', ''
    try:
        body = msg.get_body(preferencelist=('plain', 'html'))
        if body is not None:
            content = body.get_content()
            kind = body.get_content_type()
            text = html_to_text(content) if kind == 'text/html' else content
    except Exception as e:
        text = '(the text of this message could not be decoded: %s)' % e
    attachments = []
    try:
        for part in msg.iter_attachments():
            fn = part.get_filename() or part.get_content_type()
            attachments.append(str(fn)[:200])
    except Exception:
        pass
    print(json.dumps({
        'name': name, 'size': len(raw),
        'from': hdr(msg, 'From'), 'to': hdr(msg, 'To'), 'cc': hdr(msg, 'Cc'), 'date': hdr(msg, 'Date'),
        'subject': hdr(msg, 'Subject'), 'message_id': hdr(msg, 'Message-ID'),
        'kind': kind, 'text': text[:TEXT_MAX], 'text_cut': len(text) > TEXT_MAX,
        'attachments': attachments[:50],
        'raw': raw[:RAW_SHOW].decode('utf-8', 'replace'), 'raw_cut': len(raw) > RAW_SHOW,
    }))


def main():
    a = sys.argv[1:]
    if a and a[0] == 'list':
        n = int(a[1]) if len(a) > 1 and a[1].isdigit() else 500
        cmd_list(max(1, min(n, 1000)))
    elif len(a) == 2 and a[0] == 'view':
        cmd_view(a[1])
    elif len(a) == 2 and a[0] == 'get':
        with open(find(a[1]), 'rb') as f:
            sys.stdout.write(base64.b64encode(f.read()).decode())
    elif len(a) == 2 and a[0] == 'delete':
        os.remove(find(a[1]))
        print('OK')
    else:
        sys.exit(__doc__)


if __name__ == '__main__':
    main()
