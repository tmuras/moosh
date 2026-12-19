import { Link } from 'react-router-dom';
import { CodeBlock } from '@/components/CodeBlock';

const audits = [
  { name: 'password', text: 'Users with weak passwords.' },
  { name: 'bruteforce', text: 'Brute-force login attempts and potential breaches.' },
  { name: 'tokens', text: 'Tokens and keys giving access to the site: old, unused or with admin access. Moodle 5.3.' },
  { name: 'xss', text: 'JavaScript stored in the database: forum posts, comments, profiles and so on.' },
  { name: 'data', text: 'Uploaded SVG and HTML files containing JavaScript.' },
  { name: 'code', text: 'Files which are not part of standard Moodle, and modified ones. Moodle 5.3.' },
];

export function SecurityAuditPage() {
  return (
    <div className="space-y-8">
      <div>
        <h1 className="text-3xl font-bold tracking-tight">Security Audit</h1>
        <p className="text-muted-foreground mt-2">
          The audit commands only read, they do not change the site. A finding is something to
          check, not a proof of an attack.
        </p>
      </div>

      <ul className="space-y-2">
        {audits.map((audit) => (
          <li key={audit.name}>
            <Link to={`/commands/audit/${audit.name}`} className="font-mono text-sm underline">
              audit:{audit.name}
            </Link>
            <span className="text-muted-foreground"> &mdash; {audit.text}</span>
          </li>
        ))}
      </ul>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Scheduled checks</h2>
        <p className="text-muted-foreground">
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">audit:tokens</code>,{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">audit:xss</code>,{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">audit:data</code> and{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">audit:code</code> exit with code 1 on findings when{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">--fail-on-issues</code> is given, for use in cron or CI.
          Legitimate findings are reported too, for example an administrator token or a SCORM
          package with scripts.
        </p>
        <CodeBlock>{`php moosh.php audit:tokens --fail-on-issues
php moosh.php audit:code --check-hashes --fail-on-issues -o csv`}</CodeBlock>
      </section>

      <section className="space-y-3" id="modified-files">
        <h2 className="text-xl font-semibold">Detecting modified files</h2>
        <p className="text-muted-foreground">
          By default <code className="bg-muted px-1.5 py-0.5 rounded text-sm">audit:code</code> compares only the file names.
          With <code className="bg-muted px-1.5 py-0.5 rounded text-sm">--check-hashes</code> it also compares the content,
          using a database of the files of every weekly Moodle 5.3 release.
        </p>
        <p className="text-muted-foreground">
          This includes the <code className="bg-muted px-1.5 py-0.5 rounded text-sm">vendor/</code> directory installed by
          Composer, except for the few files which Composer generates itself.
        </p>
        <CodeBlock>{`php moosh.php audit:code --check-hashes    # downloads the database on first use
php moosh.php audit:code --update-hashes   # downloads it again`}</CodeBlock>
        <p className="text-muted-foreground">
          The database is downloaded from moosh-online.com. It is signed, and moosh verifies the
          signature with its own public key on every run. It needs the PHP{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">pdo_sqlite</code> extension (Ubuntu package{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">php-sqlite3</code>).
        </p>
        <p className="text-muted-foreground">
          Someone who can change files on the server can also change moosh there. If you suspect
          that the server is compromised, run a freshly installed copy of moosh.
        </p>
      </section>
    </div>
  );
}
