#!/usr/bin/env python3
"""
Mailroom PST import: put the e-mail of a Microsoft Outlook .pst file into a
Mailroom mailbox, and extract contacts (.vcf) and calendar (.ics) for import
in the webmail.

  sudo mailroomctl import-pst user@domain archive.pst [--merge] [--folder NAME] [--unread]

Default: everything goes under one new folder (e.g. "PST import - archive"),
keeping the PST's folder structure. With --merge, Inbox / Sent Items / Deleted
Items / Drafts / Junk go into the matching Mailroom folders (English, Dutch,
French and German Outlook folder names are recognised) and other folders are
created at the top level.

Uses readpst (package pst-utils) and doveadm. Run as root.
"""
import argparse
import email.parser
import email.utils
import os
import pwd
import re
import shutil
import subprocess
import sys
import tempfile

SPECIAL = {
    'INBOX':   ['inbox', 'postvak in', 'boîte de réception', 'boite de reception', 'posteingang', 'bandeja de entrada'],
    'Sent':    ['sent items', 'sent', 'sent mail', 'verzonden items', 'verzonden', 'éléments envoyés',
                'elements envoyes', 'gesendete elemente', 'gesendete objekte'],
    'Trash':   ['deleted items', 'trash', 'verwijderde items', 'éléments supprimés', 'elements supprimes',
                'gelöschte elemente', 'gelöschte objekte'],
    'Drafts':  ['drafts', 'concepten', 'brouillons', 'entwürfe'],
    'Junk':    ['junk e-mail', 'junk email', 'junk', 'ongewenste e-mail', 'courrier indésirable',
                'courrier indesirable', 'junk-e-mail'],
    'Archive': ['archive', 'archief', 'archives', 'archiv'],
}
SPECIAL_LOOKUP = {name: target for target, names in SPECIAL.items() for name in names}
EMAIL_RE = re.compile(r'^[a-z0-9._+-]+@([a-z0-9-]+\.)+[a-z]{2,63}$')


def die(msg):
    print(f'ERROR: {msg}', file=sys.stderr)
    sys.exit(1)


def run(cmd, **kw):
    return subprocess.run(cmd, check=False, **kw)


def clean_name(name):
    # Mailbox names cannot contain the hierarchy separator or control characters
    # '/' is the folder separator, '.' is reserved by the Maildir++ storage,
    # '*' and '%' are IMAP wildcards: replace them
    name = re.sub(r'[\x00-\x1f/\\.*%]', '_', name).strip()
    if name.lower() in ('cur', 'new', 'tmp'):   # reserved by the Maildir format
        name += '_'
    return name or 'Unnamed'


def message_time(path):
    try:
        with open(path, 'rb') as f:
            hdr = email.parser.BytesHeaderParser().parse(f)
        d = hdr.get('Date')
        if d:
            return email.utils.parsedate_to_datetime(str(d)).timestamp()
    except Exception:
        pass
    return os.path.getmtime(path)


def main():
    ap = argparse.ArgumentParser(prog='mailroomctl import-pst', description='Import an Outlook .pst file into a mailbox')
    ap.add_argument('mailbox', help='full e-mail address of an existing mailbox')
    ap.add_argument('pst', help='path to the .pst file')
    ap.add_argument('--merge', action='store_true', help='put Inbox/Sent/Deleted/Drafts/Junk into the existing folders')
    ap.add_argument('--folder', help='parent folder name (default: "PST import - <file name>")')
    ap.add_argument('--unread', action='store_true', help='keep imported mail unread (default: mark as read)')
    ap.add_argument('--keep-temp', action='store_true', help=argparse.SUPPRESS)
    a = ap.parse_args()

    if os.geteuid() != 0:
        die('run as root: sudo mailroomctl import-pst ...')
    mbox = a.mailbox.strip().lower()
    if not EMAIL_RE.match(mbox):
        die(f'invalid e-mail address: {a.mailbox}')
    if run(['doveadm', 'user', mbox], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode != 0:
        die(f'mailbox {mbox} does not exist (create it in the admin panel first)')
    pst = os.path.abspath(a.pst)
    if not os.path.isfile(pst):
        die(f'file not found: {a.pst}')
    if shutil.which('readpst') is None:
        die('readpst not found - install it with: sudo apt install pst-utils')
    try:
        vmail = pwd.getpwnam('vmail')
    except KeyError:
        die('system user vmail not found - is Mailroom installed?')

    size = os.path.getsize(pst)
    free = shutil.disk_usage('/var/tmp').free
    if free < size * 3:
        die(f'not enough free space in /var/tmp: need about {size * 3 // 2**20} MB, have {free // 2**20} MB')

    stem = os.path.splitext(os.path.basename(pst))[0]
    parent = clean_name(a.folder or f'PST import - {stem}')
    work = tempfile.mkdtemp(prefix='mailroom-pst-', dir='/var/tmp')
    out = os.path.join(work, 'out')
    md = os.path.join(work, 'maildir')
    os.makedirs(out)

    try:
        print(f'==> Reading {os.path.basename(pst)} ({size // 2**20} MB) - this can take a while')
        r = run(['readpst', '-e', '-8', '-b', '-q', '-o', out, pst])
        if r.returncode != 0:
            die('readpst could not read the file (is it a valid, non password-protected .pst?)')

        # readpst puts everything under one top folder named after the PST; skip it
        root = out
        while True:
            entries = [e for e in os.listdir(root) if not e.startswith('.')]
            dirs = [e for e in entries if os.path.isdir(os.path.join(root, e))]
            files = [e for e in entries if os.path.isfile(os.path.join(root, e))]
            if len(dirs) == 1 and not files:
                root = os.path.join(root, dirs[0])
            else:
                break

        for d in ('cur', 'new', 'tmp'):
            os.makedirs(os.path.join(md, d), exist_ok=True)

        flags = '' if a.unread else 'S'
        counts = {}
        vcards, ics_blocks, tz_blocks = [], [], {}
        n = 0
        for dirpath, dirnames, filenames in os.walk(root):
            dirnames.sort()
            rel = os.path.relpath(dirpath, root)
            parts = [] if rel == '.' else [clean_name(p) for p in rel.split(os.sep)]
            emls = sorted(f for f in filenames if f.lower().endswith('.eml'))

            for f in filenames:
                p = os.path.join(dirpath, f)
                low = f.lower()
                if low.endswith('.vcf'):
                    with open(p, 'r', encoding='utf-8', errors='replace') as fh:
                        vcards.append(fh.read().strip())
                elif low.endswith('.ics'):
                    with open(p, 'r', encoding='utf-8', errors='replace') as fh:
                        txt = fh.read()
                    for m in re.finditer(r'BEGIN:(VEVENT|VTODO|VTIMEZONE)\r?\n.*?END:\1\r?\n?', txt, re.S):
                        block = m.group(0).rstrip('\r\n')
                        if m.group(1) == 'VTIMEZONE':
                            tzid = re.search(r'^TZID:(.*)$', block, re.M)
                            tz_blocks[tzid.group(1).strip() if tzid else block] = block
                        else:
                            ics_blocks.append(block)
            if not emls:
                continue

            # Work out the destination mailbox for this PST folder
            if a.merge:
                target = list(parts) or ['INBOX']
                if target[0].lower() in SPECIAL_LOOKUP:
                    target[0] = SPECIAL_LOOKUP[target[0].lower()]
            else:
                target = [parent] + (parts or ['Inbox'])
            name = '/'.join(target)
            dest = md if target == ['INBOX'] else os.path.join(md, *target)
            for d in ('cur', 'new', 'tmp'):
                os.makedirs(os.path.join(dest, d), exist_ok=True)

            for f in emls:
                src = os.path.join(dirpath, f)
                ts = message_time(src)
                n += 1
                fn = f'{int(ts)}.M{n}P{os.getpid()}.pstimport:2,{flags}'
                dst = os.path.join(dest, 'cur', fn)
                shutil.copyfile(src, dst)
                os.utime(dst, (ts, ts))
            counts[name] = counts.get(name, 0) + len(emls)

        total = sum(counts.values())
        if total:
            for dp, _, _ in os.walk(work):
                os.chown(dp, vmail.pw_uid, vmail.pw_gid)
            for dp, _, fs in os.walk(md):
                for f in fs:
                    os.chown(os.path.join(dp, f), vmail.pw_uid, vmail.pw_gid)
            print(f'==> Importing {total} messages into {mbox}')
            r = run(['doveadm', 'import', '-u', mbox, '-s', f'maildir:{md}:LAYOUT=fs:UTF-8', '', 'all'])
            if r.returncode != 0:
                die('doveadm import failed (see the message above). Folders imported before the error '
                    'are already in the mailbox; remove them before trying again.')
            for name in sorted(counts):
                print(f'  ✓ {counts[name]:6d}  {name}')
        else:
            print('  (no e-mail messages found in the PST)')

        # Contacts and calendar: files to import in SOGo
        outdir = os.path.join(os.path.dirname(pst), f'{stem}-contacts-calendar')
        extra = []
        if vcards:
            os.makedirs(outdir, exist_ok=True)
            with open(os.path.join(outdir, 'contacts.vcf'), 'w', encoding='utf-8') as fh:
                fh.write('\r\n'.join(vcards) + '\r\n')
            os.chmod(os.path.join(outdir, 'contacts.vcf'), 0o644)
            extra.append(f'{len(vcards)} contacts -> {outdir}/contacts.vcf')
        if ics_blocks:
            os.makedirs(outdir, exist_ok=True)
            with open(os.path.join(outdir, 'calendar.ics'), 'w', encoding='utf-8') as fh:
                fh.write('BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Mailroom//PST import//EN\r\n')
                for b in list(tz_blocks.values()) + ics_blocks:
                    fh.write(b.replace('\r\n', '\n').replace('\n', '\r\n') + '\r\n')
                fh.write('END:VCALENDAR\r\n')
            os.chmod(os.path.join(outdir, 'calendar.ics'), 0o644)
            extra.append(f'{len(ics_blocks)} calendar items -> {outdir}/calendar.ics')
        if extra:
            print('==> Contacts / calendar (import these in webmail: Address Book or Calendar menu -> Import)')
            for e in extra:
                print(f'  ✓ {e}')
        print('Done. Importing the same PST again would create duplicates.')
    finally:
        if not a.keep_temp:
            shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
