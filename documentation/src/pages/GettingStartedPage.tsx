import { CodeBlock } from '@/components/CodeBlock';

export function GettingStartedPage() {
  return (
    <div className="space-y-8">
      <div>
        <h1 className="text-3xl font-bold tracking-tight">Getting Started</h1>
        <p className="text-muted-foreground mt-2">
          Install moosh2 and run your first command.
        </p>
      </div>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Requirements</h2>
        <ul className="list-disc list-inside space-y-1 text-muted-foreground">
          <li>PHP 8.3 or higher</li>
          <li>Composer (only when installing from GitHub or with Composer)</li>
          <li>A working Moodle installation (5.2+)</li>
        </ul>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Ubuntu package (PPA)</h2>
        <p className="text-muted-foreground">
          For Ubuntu 24.04 (noble). Installs the <code className="bg-muted px-1.5 py-0.5 rounded text-sm">moosh2</code> command
          and keeps it up to date with the rest of the system:
        </p>
        <CodeBlock>{`sudo add-apt-repository ppa:zabuch/ppa
sudo apt update
sudo apt install moosh2`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">PHAR file</h2>
        <p className="text-muted-foreground">
          A single file that works on any system with PHP. It is rebuilt automatically from the
          latest code in the 2.x branch:
        </p>
        <CodeBlock>{`wget https://github.com/tmuras/moosh/releases/download/phar-latest/moosh.phar
php moosh.phar --version

# Optionally, make it available as the moosh2 command
sudo install -m 755 moosh.phar /usr/local/bin/moosh2`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Installation from GitHub</h2>
        <CodeBlock>{`git clone -b 2.x https://github.com/tmuras/moosh.git moosh2
cd moosh2
composer install`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Using Composer</h2>
        <CodeBlock>{`composer require tmuras/moosh:2.x@dev`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Basic Usage</h2>
        <p className="text-muted-foreground">
          How you run moosh2 depends on how you installed it. The examples in this documentation
          use <code className="bg-muted px-1.5 py-0.5 rounded text-sm">php moosh.php</code>; replace it with the form that
          matches your installation:
        </p>
        <CodeBlock>{`# Ubuntu package
moosh2 <command> [options] [arguments]

# PHAR file
php moosh.phar <command> [options] [arguments]

# GitHub checkout
php moosh.php <command> [options] [arguments]`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Moodle Path Detection</h2>
        <p className="text-muted-foreground">
          moosh2 automatically detects the Moodle installation by walking up the directory tree
          from the current working directory. It looks for <code className="bg-muted px-1.5 py-0.5 rounded text-sm">config.php</code>,{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">version.php</code>, and{' '}
          <code className="bg-muted px-1.5 py-0.5 rounded text-sm">lib/moodlelib.php</code> to
          identify the Moodle root.
        </p>
        <p className="text-muted-foreground">
          Alternatively, specify the path explicitly:
        </p>
        <CodeBlock>{`php moosh.php course:list --moodle-path=/var/www/moodle`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Your First Commands</h2>
        <CodeBlock>{`# List all courses
php moosh.php course:list

# List courses as JSON
php moosh.php course:list -o json

# Get site information
php moosh.php site:info

# List installed plugins
php moosh.php plugin:list

# List users
php moosh.php user:list`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Shell Completion</h2>
        <p className="text-muted-foreground">
          Bash and zsh can complete command names and their options. The Ubuntu package sets this
          up for <code className="bg-muted px-1.5 py-0.5 rounded text-sm">moosh2</code> (from version 2.5). With a GitHub
          checkout, use the files in the <code className="bg-muted px-1.5 py-0.5 rounded text-sm">completions/</code> directory:
        </p>
        <CodeBlock>{`# bash: add to ~/.bashrc
source /path/to/moosh2/completions/moosh.bash

# zsh: add to ~/.zshrc, after compinit
source /path/to/moosh2/completions/_moosh`}</CodeBlock>
      </section>

      <section className="space-y-3">
        <h2 className="text-xl font-semibold">Getting Help</h2>
        <p className="text-muted-foreground">
          Use the <code className="bg-muted px-1.5 py-0.5 rounded text-sm">help</code> command
          or <code className="bg-muted px-1.5 py-0.5 rounded text-sm">--help</code> flag to get
          detailed information about any command:
        </p>
        <CodeBlock>{`php moosh.php help course:list
php moosh.php course:list --help`}</CodeBlock>
      </section>
    </div>
  );
}
