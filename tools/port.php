<?php
// tools/port.php: rough PHP -> VIBES converter. Token based, no parser, no compiler.
// Produces a DRAFT. Every output file is reviewed by hand before it is kept.
//
// Run through the stock image (no installs):
//   docker run --rm -v "$PWD":/w -w /w php:8.3-cli php tools/port.php <in.php> <out.vibe>

declare(strict_types=1);

final class Port
{
    private const ASSIGN = [
        '=' => null, '+=' => '+', '-=' => '-', '*=' => '*', '/=' => '/', '%=' => '%',
        '.=' => 'stuck to', '??=' => 'or else', '|=' => '|', '&=' => '&', '^=' => '^', '**=' => '**',
    ];
    private const BIN = [
        '===' => 'is literally', '!==' => 'is not literally',
        '==' => 'is basically', '!=' => 'is not basically', '<>' => 'is not basically',
        '&&' => 'and', '||' => 'or', 'and' => 'and', 'or' => 'or', 'xor' => 'xor',
        '??' => 'or else', '.' => 'stuck to', '*' => '*', '/' => '/', '%' => '%', '**' => '**',
        '<' => '<', '>' => '>', '<=' => '<=', '>=' => '>=', '<=>' => '<=>', '|' => '|', '^' => '^',
        '<<' => '<<', '>>' => '>>',
    ];
    private const KEYWORD = ['true' => 'yeah', 'false' => 'nah', 'null' => 'ghosted'];
    private const MAGIC = [
        '__construct' => 'when summoned', '__get' => 'when someone asks for', '__set' => 'when someone sets',
        '__call' => 'when someone calls', '__callStatic' => 'when someone calls on my type',
        '__toString' => 'when spoken', '__invoke' => 'when poked', '__isset' => 'when someone checks on',
        '__unset' => 'when someone forgets',
    ];
    private const CASTS = [T_STRING_CAST, T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST, T_ARRAY_CAST, T_OBJECT_CAST];

    /** @var list<array{0: int|string, 1: string}> */
    private array $t = [];
    private int $i = 0;
    private int $n = 0;
    private int $depth = 0;
    /** @var list<string> */
    private array $lines = [];
    private bool $pending = false;
    /** @var array<string, true> */
    private array $declared = [];
    private int $lhsStart = -1;

    public function __construct(string $src)
    {
        foreach (token_get_all($src) as $tok) {
            if (is_array($tok)) {
                if (in_array($tok[0], [T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG], true)) {
                    continue;
                }
                $this->t[] = [$tok[0], $tok[1]];
            } else {
                $this->t[] = [$tok, $tok];
            }
        }
        $this->n = count($this->t);
    }

    public function run(): string
    {
        $this->statements();
        if ($this->i < $this->n) {
            $this->fail('unbalanced }');
        }
        return implode("\n", $this->lines) . "\n";
    }

    // ---- token access -------------------------------------------------

    private function k(int $o = 0): int|string|null
    {
        $j = $this->i + $o;
        return $j < $this->n ? $this->t[$j][0] : null;
    }

    private function v(int $o = 0): string
    {
        $j = $this->i + $o;
        return $j < $this->n ? $this->t[$j][1] : '';
    }

    private function next(): string
    {
        return $this->t[$this->i++][1];
    }

    private function expect(string $text): void
    {
        if ($this->v() !== $text) {
            $this->fail("expected '$text'");
        }
        $this->i++;
    }

    private function kw(string $word): bool
    {
        return strtolower($this->v()) === $word
            && $this->k() !== T_CONSTANT_ENCAPSED_STRING
            && $this->k() !== T_VARIABLE;
    }

    private function fail(string $msg): never
    {
        $ctx = [];
        for ($j = max(0, $this->i - 10); $j < min($this->n, $this->i + 10); $j++) {
            $ctx[] = $this->t[$j][1];
        }
        throw new RuntimeException($msg . ' at token ' . $this->i . ': ' . implode(' ', $ctx));
    }

    private function varName(string $tok): string
    {
        return $tok === '$this' ? 'me' : substr($tok, 1);
    }

    private function declare(string $name): void
    {
        $this->declared[$name] = true;
    }

    // ---- output --------------------------------------------------------

    private function ind(): string
    {
        return str_repeat('    ', $this->depth);
    }

    private function line(string $s): void
    {
        $this->lines[] = rtrim($this->ind() . $s);
    }

    /** Emit the pending closing brace of the last block, if any. */
    private function flush(): void
    {
        if ($this->pending) {
            $this->lines[] = $this->ind() . '}';
            $this->pending = false;
        }
    }

    /** Consumes #[...] attribute groups and returns their text. */
    private function attributes(): array
    {
        $out = [];
        while ($this->k() === T_ATTRIBUTE) {
            $this->i++;
            $txt = '#[';
            $depth = 1;
            while ($depth > 0) {
                $tv = $this->next();
                if ($tv === '[') {
                    $depth++;
                } elseif ($tv === ']') {
                    $depth--;
                }
                $txt .= $tv === ']' ? ']' : ' ' . $tv;
            }
            $out[] = trim(str_replace('[ ', '[', $txt));
        }
        return $out;
    }

    private function isContinuation(): bool
    {
        return $this->kw('else') || $this->kw('elseif') || $this->kw('catch') || $this->kw('finally');
    }

    // ---- statements ----------------------------------------------------

    private function statements(): void
    {
        while ($this->i < $this->n && $this->v() !== '}') {
            if (!$this->isContinuation()) {
                $this->flush();
            }
            $this->statement();
        }
        $this->flush();
    }

    /** Emit `header {`, the body, and leave the closing brace pending. */
    private function block(string $header, bool $cont): void
    {
        if ($this->pending && $cont) {
            $this->lines[] = $this->ind() . '} ' . $header . ' {';
            $this->pending = false;
        } else {
            $this->flush();
            $this->line($header . ' {');
        }
        $this->expect('{');
        $this->depth++;
        $this->statements();
        $this->expect('}');
        $this->depth--;
        $this->pending = true;
    }

    /** A block with its own variable scope (functions and methods). */
    private function scoped(string $header, array $names): void
    {
        $saved = $this->declared;
        $this->declared = array_fill_keys($names, true);
        $this->block($header, false);
        $this->declared = $saved;
    }

    private function statement(): void
    {
        if ($this->k() === T_ATTRIBUTE) {
            foreach ($this->attributes() as $a) {
                $this->line('ngl ' . $a);
            }
            return;
        }
        $k = $this->k();
        $v = $this->v();

        if ($k === T_DOC_COMMENT) {
            $this->docblock();
            return;
        }
        if ($k === T_COMMENT) {
            $this->comment();
            return;
        }
        if ($v === ';') {
            $this->i++;
            return;
        }
        if ($this->kw('else')) {
            $this->i++;
            if ($this->kw('if')) {
                $this->i++;
                $this->block('or if ' . $this->parenExpr(), true);
                return;
            }
            $this->block('or nah', true);
            return;
        }
        if ($this->kw('elseif')) {
            $this->i++;
            $this->block('or if ' . $this->parenExpr(), true);
            return;
        }
        if ($this->kw('catch')) {
            $this->i++;
            $this->block('if it flops ' . $this->catchSpec(), true);
            return;
        }
        if ($this->kw('finally')) {
            $this->i++;
            $this->block('no matter what', true);
            return;
        }
        if ($this->kw('if')) {
            $this->i++;
            $this->block('if ' . $this->parenExpr(), false);
            return;
        }
        if ($this->kw('while')) {
            $this->i++;
            $this->block('keep going while ' . $this->parenExpr(), false);
            return;
        }
        if ($this->kw('for')) {
            $this->i++;
            $this->forHead();
            return;
        }
        if ($this->kw('foreach')) {
            $this->i++;
            $this->foreachHead();
            return;
        }
        if ($this->kw('do')) {
            $this->i++;
            $this->flush();
            $this->line('at least once {');
            $this->expect('{');
            $this->depth++;
            $this->statements();
            $this->expect('}');
            $this->depth--;
            $this->expect('while');
            $cond = $this->parenExpr();
            $this->expect(';');
            $this->lines[] = $this->ind() . '} keep going while ' . $cond;
            return;
        }
        if ($this->kw('try')) {
            $this->i++;
            $this->block('risk it', false);
            return;
        }
        if ($this->kw('return')) {
            $this->i++;
            if ($this->v() !== ';' && $this->findTop([';']) === 'assign') {
                // return LHS = RHS; lowers to an assignment line, then serve LHS
                $start = $this->i;
                $lhs = $this->expr(array_keys(self::ASSIGN));
                $this->i = $start;
                $this->line($this->assignOrExpr([';']));
                $this->line("serve $lhs");
                $this->expect(';');
                return;
            }
            $e = $this->v() === ';' ? '' : ' ' . $this->expr([';']);
            $this->line('serve' . $e);
            $this->expect(';');
            return;
        }
        if ($this->kw('throw')) {
            $this->i++;
            $this->line('yeet ' . $this->expr([';']));
            $this->expect(';');
            return;
        }
        if ($this->kw('echo')) {
            $this->i++;
            $this->line('say ' . $this->expr([';']));
            $this->expect(';');
            return;
        }
        if ($this->kw('break') || $this->kw('continue')) {
            $word = $this->next();
            $lvl = $this->k() === T_LNUMBER ? ' ' . $this->next() : '';
            $this->line(($word === 'break' ? 'ok stop' : 'skip') . $lvl);
            $this->expect(';');
            return;
        }
        if ($this->kw('unset')) {
            $this->i++;
            $this->expect('(');
            $items = [];
            while ($this->v() !== ')') {
                $items[] = $this->expr([',', ')']);
                if ($this->v() === ',') {
                    $this->i++;
                }
            }
            $this->expect(')');
            $this->line('forget ' . implode(', ', $items));
            $this->expect(';');
            return;
        }
        if ($this->kw('namespace')) {
            $this->i++;
            $name = $this->next();
            $this->line('the scene is ' . $name);
            $this->expect(';');
            return;
        }
        if ($this->kw('use')) {
            $this->i++;
            $this->line('rolling with ' . $this->tokensUntil(';'));
            $this->expect(';');
            return;
        }
        if ($this->kw('declare')) {
            $this->i++;
            $this->expect('(');
            $this->line('ngl declare(' . $this->tokensUntil(')') . ')');
            $this->expect(')');
            $this->expect(';');
            return;
        }
        if ($this->kw('const')) {
            $this->i++;
            $name = $this->next();
            $this->expect('=');
            $this->line('forever ' . $name . ' = ' . $this->expr([';']));
            $this->expect(';');
            return;
        }
        if ($this->kw('function') && $this->k(1) === T_STRING) {
            $this->i++;
            $name = $this->next();
            [$sig, $names] = $this->params();
            $ret = $this->returnType([]);
            $this->scoped("can $name$sig$ret", $names);
            return;
        }
        if ($this->kw('abstract') || $this->kw('final') || $this->kw('readonly')
            || $this->kw('class') || $this->kw('interface') || $this->kw('trait')
            || ($this->kw('enum') && $this->k(1) === T_STRING)) {
            $this->classDecl();
            return;
        }
        if ($this->kw('switch')) {
            $this->i++;
            $this->switchStatement();
            return;
        }
        foreach (['global', 'goto'] as $w) {
            if ($this->kw($w)) {
                $this->fail("unsupported statement: $w");
            }
        }
        if ($this->kw('static') && $this->k(1) === T_VARIABLE) {
            // static $x = v; keeps its value between calls
            $this->i++;
            $name = $this->varName($this->next());
            if ($this->v() === '=') {
                $this->i++;
                $this->line("remember $name = " . $this->expr([';']));
            } else {
                $this->line("remember $name");
            }
            $this->expect(';');
            $this->declare($name);
            return;
        }
        if ($v === '{') {
            $this->fail('bare blocks are unsupported');
        }

        $this->line($this->assignOrExpr([';']));
        if ($this->v() === '}') {
            return;
        }
        $this->expect(';');
    }

    // ---- control-flow heads --------------------------------------------

    private function parenExpr(): string
    {
        $this->expect('(');
        $e = $this->expr([')']);
        $this->expect(')');
        return $e;
    }

    /**
     * switch lowers to `depends on` with block arms. Only grouped labels and arms that end in
     * return, throw, continue or break are accepted: a fallthrough or a break nested in an arm
     * would change meaning, so those fail and are ported by hand.
     */
    private function switchStatement(): void
    {
        $subject = $this->parenExpr();
        $this->expect('{');
        $this->flush();
        // switch compares loosely (==), so it uses `depends on X loosely`; match is strict (===)
        $this->line("depends on $subject loosely {");
        $this->depth++;
        $elseBody = null; // body of `default`, written once more as the final else arm
        while ($this->v() !== '}') {
            $labels = [];
            while ($this->kw('case') || $this->kw('default')) {
                if ($this->kw('default')) {
                    $this->i++;
                    $labels[] = 'else';
                } else {
                    $this->i++;
                    $labels[] = $this->expr([':']);
                }
                $this->expect(':');
            }
            if ($labels === []) {
                $this->fail('expected case or default in switch');
            }
            $hasDefault = in_array('else', $labels, true);
            $caseLabels = array_values(array_filter($labels, fn($l) => $l !== 'else'));

            // the arm body is written at the arm's depth + 1; it is re-used for `else` if needed
            $armStart = count($this->lines);
            if ($caseLabels !== []) {
                $this->line(implode(', ', $caseLabels) . ' => {');
            }
            $bodyStart = count($this->lines);
            $this->depth++;
            while ($this->v() !== '}' && !$this->kw('case') && !$this->kw('default')) {
                if (!$this->isContinuation()) {
                    $this->flush();
                }
                $this->statement();
            }
            $this->flush();
            $this->depth--;

            $arm = array_slice($this->lines, $bodyStart);
            $content = array_keys(array_filter($arm, fn($l) => !str_starts_with(trim($l), 'ngl ')));
            $terminal = $content === [];
            if ($content !== []) {
                $lastOff = end($content);
                if (trim($arm[$lastOff]) === 'ok stop') {
                    unset($arm[$lastOff]); // a trailing break ends the arm
                    $terminal = true;
                }
            }
            // a break nested in a loop inside the arm is fine; PORT_RELAX_BREAK=1 skips this check
            // so that a file can be reviewed by hand
            foreach ($arm as $al) {
                if (trim($al) === 'ok stop' && getenv('PORT_RELAX_BREAK') !== '1') {
                    $this->fail('break inside a switch arm is unsupported');
                }
            }
            $rest = array_values(array_filter($arm, fn($l) => !str_starts_with(trim($l), 'ngl ')));
            if (!$terminal && $rest !== []) {
                $terminal = (bool) preg_match('/^(serve|yeet|skip)\b/', trim(end($rest)));
            }
            if (!$terminal) {
                $this->fail('switch fallthrough is unsupported');
            }

            $this->lines = array_slice($this->lines, 0, $armStart);
            if ($hasDefault) {
                $elseBody = array_values($arm);
            }
            if ($caseLabels !== []) {
                $this->lines = array_merge($this->lines, [$this->ind() . implode(', ', $caseLabels) . ' => {'],
                    array_values($arm), [$this->ind() . '}']);
            }
        }
        if ($elseBody !== null) {
            $this->line('else => {');
            $this->lines = array_merge($this->lines, $elseBody, [$this->ind() . '}']);
        }
        $this->depth--;
        $this->expect('}');
        $this->line('}');
    }

    private function forHead(): void
    {
        $this->expect('(');
        $init = $this->v() === ';' ? '' : $this->assignOrExpr([';']);
        $this->expect(';');
        $cond = $this->v() === ';' ? '' : $this->expr([';']);
        $this->expect(';');
        $step = $this->v() === ')' ? '' : $this->assignOrExpr([')']);
        $this->expect(')');
        $this->block("loop ($init; $cond; $step)", false);
    }

    private function foreachHead(): void
    {
        $this->expect('(');
        $subject = $this->expr(['as']);
        $this->expect('as');
        $first = $this->expr(['=>', ')']);
        if ($this->v() === '=>') {
            $this->i++;
            $key = $first;
            $val = $this->expr([')']);
            $this->declare($key);
        } else {
            $key = null;
            $val = $first;
        }
        $this->declare($val);
        $this->expect(')');
        $head = $key === null
            ? "go thru $subject as $val"
            : "go thru $subject as $key, $val";
        $this->block($head, false);
    }

    private function catchSpec(): string
    {
        $this->expect('(');
        $types = [];
        while ($this->k() !== T_VARIABLE && $this->v() !== ')') {
            $tv = $this->next();
            if ($tv !== '|') {
                $types[] = $tv;
            }
        }
        $type = implode(' | ', $types);
        if ($this->k() === T_VARIABLE) {
            $name = $this->varName($this->next());
            $this->declare($name);
            $this->expect(')');
            return "($name: $type)";
        }
        $this->expect(')');
        return "($type)";
    }

    // ---- assignments ---------------------------------------------------

    /** Text up to (not including) a stop token at depth 0, tokens joined by spaces. */
    private function tokensUntil(string $stop): string
    {
        $parts = [];
        while ($this->i < $this->n && $this->v() !== $stop) {
            $parts[] = $this->next();
        }
        return str_replace(' ,', ',', implode(' ', $parts));
    }

    /**
     * Scans ahead (no consuming) to the first stop at depth 0. Returns 'assign' if an
     * assignment operator comes first, 'postfix' if a trailing ++/-- comes right before the stop,
     * or null.
     */
    private function findTop(array $stops): ?string
    {
        $depth = 0;
        $result = null;
        for ($j = $this->i; $j < $this->n; $j++) {
            $tv = $this->t[$j][1];
            if (in_array($this->t[$j][0], [T_ENCAPSED_AND_WHITESPACE, T_CONSTANT_ENCAPSED_STRING], true)) {
                continue; // text inside a string literal is not code
            }
            if ($depth === 0 && in_array($tv, $stops, true)) {
                break;
            }
            if (in_array($tv, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($tv, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && array_key_exists($tv, self::ASSIGN)) {
                return 'assign';
            } elseif ($depth === 0 && ($this->t[$j][0] === T_INC || $this->t[$j][0] === T_DEC)
                && $j + 1 < $this->n && in_array($this->t[$j + 1][1], $stops, true)) {
                $result = 'postfix';
            }
        }
        return $result;
    }

    /** An expression statement or a for-part, with assignment and ++/-- lowered. */
    private function assignOrExpr(array $stops): string
    {
        $found = $this->findTop($stops) === 'assign';

        if ($this->findTop($stops) === 'postfix') {
            $lhs = $this->expr(['++', '--']);
            $op = $this->next();
            return "$lhs is now $lhs " . ($op === '++' ? '+' : '-') . ' 1';
        }

        if ($found) {
            $lhs = $this->expr(array_keys(self::ASSIGN));
            $op = $this->next();
            $rhs = $this->expr($stops);
            $bin = self::ASSIGN[$op];
            $simple = (bool) preg_match('/^[A-Za-z_]\w*$/', $lhs);
            if ($simple && !isset($this->declared[$lhs]) && ($bin === null || $op === '??=')) {
                $this->declare($lhs);
                return "honestly $lhs is $rhs";
            }
            if ($bin === null) {
                return "$lhs is now $rhs";
            }
            return "$lhs is now $lhs $bin ($rhs)";
        }

        $tk = $this->k();
        $tn = $this->k(1);
        if ($tk === T_VARIABLE && ($tn === T_INC || $tn === T_DEC)) {
            $name = $this->varName($this->next());
            $op = $this->next();
            return "$name is now $name " . ($op === '++' ? '+' : '-') . ' 1';
        }
        if (($tk === T_INC || $tk === T_DEC) && $this->k(1) === T_VARIABLE) {
            $op = $this->next();
            $name = $this->varName($this->next());
            return "$name is now $name " . ($op === '++' ? '+' : '-') . ' 1';
        }

        return $this->expr($stops);
    }

    // ---- expressions ---------------------------------------------------

    /** The assignment operator that ends the lvalue chain starting at the token just consumed, if any. */
    private function chainAssignOp(): ?string
    {
        $j = $this->i; // the first token was consumed already; the chain continues here
        while ($j < $this->n) {
            $tv = $this->t[$j][1];
            if (in_array($tv, ['->', '?->', '::'], true)) {
                $j += 2;
            } elseif ($tv === '[' || $tv === '(') {
                $close = $tv === '[' ? ']' : ')';
                $depth = 0;
                do {
                    $tv2 = $this->t[$j][1];
                    if ($tv2 === $tv) {
                        $depth++;
                    } elseif ($tv2 === $close) {
                        $depth--;
                    }
                    $j++;
                } while ($depth > 0 && $j < $this->n);
            } else {
                break;
            }
        }
        return $j < $this->n && array_key_exists($this->t[$j][1], self::ASSIGN) ? $this->t[$j][1] : null;
    }

    /**
     * Converts an expression. Stops (without consuming) at a stop token at bracket depth 0,
     * or at any unmatched closing bracket.
     */
    private function expr(array $stops): string
    {
        $out = '';
        $closers = [];
        $operand = false;

        while ($this->i < $this->n) {
            $k = $this->k();
            $v = $this->v();

            if ($closers === [] && (in_array($v, $stops, true) || $v === ')' || $v === ']' || $v === '}')) {
                break;
            }

            $this->i++;

            if ($k === T_COMMENT || $k === T_DOC_COMMENT) {
                continue;
            }
            if ($k === T_ATTRIBUTE) {
                $this->i--;
                $this->attributes();
                continue;
            }
            if ($k === T_START_HEREDOC) {
                $nowdoc = str_starts_with($v, "<<<'");
                $parts = '';
                while ($this->k() !== T_END_HEREDOC) {
                    $tk = $this->k();
                    $tv = $this->next();
                    if ($nowdoc) {
                        $parts .= $tv;
                    } elseif ($tk === T_VARIABLE) {
                        $inner = $this->varName($tv);
                        while ($this->k() === T_OBJECT_OPERATOR) {
                            $this->i++;
                            $inner .= '.' . $this->next();
                        }
                        $parts .= '{' . $inner . '}';
                    } elseif ($tk === T_CURLY_OPEN) {
                        $inner = $this->expr(['}']);
                        $this->expect('}');
                        $parts .= '{' . $inner . '}';
                    } else {
                        $parts .= str_replace('"', '\\"', $tv);
                    }
                }
                $this->i++;
                $parts = rtrim($parts, "\n");
                $out .= $nowdoc ? "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $parts) . "'" : '"' . $parts . '"';
                $operand = true;
                continue;
            }
            $chainStart = $k === T_VARIABLE || (in_array($k, [T_STATIC, T_STRING], true)
                && in_array($this->v(), ['::', '('], true));
            $chainOp = $chainStart && $this->i - 1 !== $this->lhsStart ? $this->chainAssignOp() : null;
            if ($chainOp !== null && ($closers !== [] || !in_array($chainOp, $stops, true))) {
                // assignment used as a value: (LHS = RHS) lowers to (LHS is now RHS)
                $this->i--;
                $savedLhs = $this->lhsStart;
                $this->lhsStart = $this->i;
                $lhs = $this->expr(array_keys(self::ASSIGN));
                $this->lhsStart = $savedLhs;
                $op = $this->next();
                $rhs = $this->expr($stops);
                $bin = self::ASSIGN[$op];
                $out .= $bin === null
                    ? "($lhs is now $rhs)"
                    : "($lhs is now $lhs $bin ($rhs))";
                $operand = true;
                continue;
            }
            if ($k === T_VARIABLE) {
                $out .= $this->varName($v);
                $operand = true;
                continue;
            }
            if ($k === T_OBJECT_OPERATOR || $k === T_NULLSAFE_OBJECT_OPERATOR) {
                $sep = $k === T_NULLSAFE_OBJECT_OPERATOR ? '?.' : '.';
                if ($this->k() === T_VARIABLE) {
                    $out .= $sep . '[' . $this->varName($this->next()) . ']';
                } elseif ($this->v() === '{') {
                    $this->i++;
                    $inner = $this->expr(['}']);
                    $this->expect('}');
                    $out .= $sep . '{' . $inner . '}';
                } else {
                    $out .= $sep . $this->next();
                }
                $operand = true;
                continue;
            }
            if ($k === T_DOUBLE_COLON) {
                if ($this->k() === T_CLASS) {
                    $this->i++;
                } elseif ($this->v() === '{') {
                    $this->i++;
                    $inner = $this->expr(['}']);
                    $this->expect('}');
                    $out .= '.{' . $inner . '}';
                } elseif ($this->k() === T_VARIABLE && $this->v(1) === '(') {
                    $out .= '.[' . $this->varName($this->next()) . ']';
                } elseif ($this->k() === T_VARIABLE) {
                    $out .= '.' . $this->varName($this->next());
                } else {
                    $out .= '.' . $this->next();
                }
                $operand = true;
                continue;
            }
            if ($k === T_STATIC) {
                if (in_array($this->k(), [T_FUNCTION, T_FN], true)) {
                    continue;
                }
                $out .= 'whoever';
                $operand = true;
                continue;
            }
            if ($k === T_STRING) {
                $lv = strtolower($v);
                $out .= self::KEYWORD[$lv] ?? match ($lv) {
                    'self' => 'my type',
                    'parent' => 'the og',
                    default => $v,
                };
                $operand = true;
                continue;
            }
            if (in_array($k, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_LNUMBER,
                T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, T_CLASS_C, T_DIR, T_FILE, T_LINE], true)) {
                $out .= $v;
                $operand = true;
                continue;
            }
            if ($k === T_NEW && $this->k() === T_CLASS) {
                $this->i++;
                $args = $this->v() === '(' ? $this->argList() : '()';
                $ext = [];
                $imp = [];
                if ($this->kw('extends')) {
                    $this->i++;
                    $ext = $this->nameList(['implements', '{']);
                }
                if ($this->kw('implements')) {
                    $this->i++;
                    $imp = $this->nameList(['{']);
                }
                $head = 'summon class' . $args
                    . ($ext !== [] ? ' is lowkey a ' . implode(', ', $ext) : '')
                    . ($imp !== [] ? ' lives up to ' . implode(', ', $imp) : '');
                $savedLines = $this->lines;
                $this->lines = [];
                $this->expect('{');
                $this->depth++;
                $this->members();
                $this->expect('}');
                $this->depth--;
                $body = $this->lines;
                $this->lines = $savedLines;
                $out .= $head . " {\n" . implode("\n", $body) . ($body !== [] ? "\n" : '') . $this->ind() . '}';
                $operand = true;
                continue;
            }
            if ($k === T_NEW) {
                $out .= 'summon ';
                $operand = false;
                continue;
            }
            if ($k === T_INSTANCEOF) {
                $out .= ' is a ';
                $operand = false;
                continue;
            }
            if ($k === T_ARRAY && $this->v() === '(') {
                $this->i++;
                $out .= '[';
                $closers[] = ']';
                $operand = false;
                continue;
            }
            if ($k === T_FUNCTION) {
                $out .= $this->closure();
                $operand = true;
                continue;
            }
            if ($k === T_FN) {
                [$sig] = $this->params();
                $ret = $this->returnType(['=>']);
                $this->expect('=>');
                $out .= 'vibe' . $sig . $ret . ' => ';
                $operand = false;
                continue;
            }
            if ($k === T_MATCH) {
                $out .= $this->matchExpr();
                $operand = true;
                continue;
            }
            if (in_array($k, self::CASTS, true)) {
                $out .= $v . ' ';
                $operand = false;
                continue;
            }
            if ($k === T_YIELD) {
                $out .= 'drip ';
                $operand = false;
                continue;
            }
            if ($k === T_YIELD_FROM) {
                $out .= 'drip from ';
                $operand = false;
                continue;
            }
            if ($k === T_THROW) {
                $out .= 'yeet ';
                $operand = false;
                continue;
            }
            if ($k === T_CLONE) {
                $out .= 'clone ';
                $operand = false;
                continue;
            }
            if ($k === '"') {
                $out .= $this->encapsed();
                $operand = true;
                continue;
            }
            if ($k === '(') {
                $out .= '(';
                $closers[] = ')';
                $operand = false;
                continue;
            }
            if ($k === '[') {
                $out .= '[';
                $closers[] = ']';
                $operand = false;
                continue;
            }
            if ($v === ')' || $v === ']') {
                $out .= array_pop($closers);
                $operand = true;
                continue;
            }
            if ($k === '!') {
                $out .= 'not ';
                $operand = false;
                continue;
            }
            if ($k === '-' || $k === '+') {
                $out .= $operand ? " $v " : $v;
                $operand = false;
                continue;
            }
            if ($v === '&') {
                $out .= $operand ? ' & ' : 'the actual ';
                $operand = false;
                continue;
            }
            if ($k === '@') {
                continue;
            }
            if ($k === '?') {
                if ($this->v() === ':') {
                    $this->i++;
                    $out .= ' ?: ';
                } else {
                    $out .= ' ? ';
                }
                $operand = false;
                continue;
            }
            if ($k === ':') {
                $out .= ' : ';
                $operand = false;
                continue;
            }
            if ($k === ',') {
                $out .= ', ';
                $operand = false;
                continue;
            }
            if ($k === T_DOUBLE_ARROW) {
                $out .= ' => ';
                $operand = false;
                continue;
            }
            if ($k === T_ELLIPSIS) {
                $out .= '...';
                $operand = false;
                continue;
            }
            if (isset(self::BIN[$v])) {
                $out .= ' ' . self::BIN[$v] . ' ';
                $operand = false;
                continue;
            }
            if ($k === T_INC || $k === T_DEC) {
                $out .= $v;
                $operand = true;
                continue;
            }
            if ($v === '=' || array_key_exists($v, self::ASSIGN)) {
                $this->fail('assignment inside an expression is unsupported');
            }
            if (preg_match('/^[a-z_]\w*$/i', $v)) {
                // isset, empty, print, exit, and other plain words
                $out .= $v;
                $operand = true;
                continue;
            }
            $this->fail("unsupported token '$v'");
        }

        if ($closers !== []) {
            $this->fail('unbalanced brackets in expression');
        }
        return $out;
    }

    /** Double-quoted string with interpolation. The opening quote is already consumed. */
    private function encapsed(): string
    {
        $s = '"';
        while ($this->k() !== '"') {
            if ($this->i >= $this->n) {
                $this->fail('unterminated string');
            }
            $tk = $this->k();
            $tv = $this->next();
            if ($tk === T_VARIABLE) {
                $inner = $this->varName($tv);
                while ($this->k() === T_OBJECT_OPERATOR) {
                    $this->i++;
                    $inner .= '.' . $this->next();
                }
                $s .= '{' . $inner . '}';
            } elseif ($tk === T_CURLY_OPEN) {
                $inner = $this->expr(['}']);
                $this->expect('}');
                $s .= '{' . $inner . '}';
            } else {
                $s .= $tv;
            }
        }
        $this->i++;
        return $s . '"';
    }

    private function matchExpr(): string
    {
        $subject = $this->parenExpr();
        $this->expect('{');
        $arms = [];
        while ($this->v() !== '}') {
            if ($this->k() === T_COMMENT || $this->k() === T_DOC_COMMENT) {
                $this->i++;
                continue;
            }
            if ($this->kw('default')) {
                $this->i++;
                $pat = 'else';
            } else {
                $pats = [$this->expr(['=>', ','])];
                while ($this->v() === ',') {
                    $this->i++;
                    $pats[] = $this->expr(['=>', ',']);
                }
                $pat = implode(', ', $pats);
            }
            $this->expect('=>');
            $val = $this->expr([',', '}']);
            $arms[] = "$pat => $val";
            if ($this->v() === ',') {
                $this->i++;
            }
        }
        $this->expect('}');
        $inner = $this->ind() . '    ';
        $body = '';
        foreach ($arms as $a) {
            $body .= $inner . $a . "\n";
        }
        return "depends on $subject {\n" . $body . $this->ind() . '}';
    }

    private function closure(): string
    {
        [$sig, $names] = $this->params();
        $bring = [];
        if ($this->kw('use')) {
            $this->i++;
            $this->expect('(');
            while ($this->v() !== ')') {
                $ref = $this->v() === '&' ? 'the actual ' : '';
                if ($ref !== '') {
                    $this->i++;
                }
                $nm = $this->varName($this->next());
                $bring[] = $ref . $nm;
                $names[] = $nm;
                if ($this->v() === ',') {
                    $this->i++;
                }
            }
            $this->expect(')');
        }
        $ret = $this->returnType([]);

        $savedLines = $this->lines;
        $savedDecl = $this->declared;
        $this->lines = [];
        $this->declared = array_fill_keys($names, true);
        $this->expect('{');
        $this->depth++;
        $this->statements();
        $this->expect('}');
        $this->depth--;
        $body = $this->lines;
        $this->lines = $savedLines;
        $this->declared = $savedDecl;

        $head = 'vibe' . $sig . ($bring !== [] ? ' bringing ' . implode(', ', $bring) : '') . $ret . ' {';
        return $head . "\n" . ($body !== [] ? implode("\n", $body) . "\n" : '') . $this->ind() . '}';
    }

    // ---- signatures ----------------------------------------------------

    /** @return array{0: string, 1: list<string>} "(…)" and the parameter names */
    private function params(): array
    {
        $this->expect('(');
        $parts = [];
        $names = [];
        while ($this->v() !== ')') {
            if ($this->k() === T_COMMENT || $this->k() === T_DOC_COMMENT) {
                $this->i++;
                continue;
            }
            $this->attributes();
            $vis = '';
            $ro = '';
            while (in_array(strtolower($this->v()), ['public', 'protected', 'private', 'readonly'], true)) {
                $w = strtolower($this->next());
                if ($w === 'readonly') {
                    $ro = 'no take-backs ';
                } else {
                    $vis = ['public' => 'out loud ', 'protected' => 'lowkey ', 'private' => 'secretly '][$w];
                }
            }
            $type = $this->typeExpr(['&', '...', ',', ')', '=']);
            $ref = '';
            if ($this->v() === '&') {
                $this->i++;
                $ref = 'the actual ';
            }
            $dots = '';
            if ($this->v() === '...') {
                $this->i++;
                $dots = '...';
            }
            if ($this->k() !== T_VARIABLE) {
                $this->fail('expected a parameter variable');
            }
            $name = $this->varName($this->next());
            $default = '';
            if ($this->v() === '=') {
                $this->i++;
                $default = ' = ' . $this->expr([',', ')']);
            }
            $parts[] = $vis . $ro . $ref . $dots . $name . ($type !== '' ? ': ' . $type : '') . $default;
            $names[] = $name;
            if ($this->v() === ',') {
                $this->i++;
            }
        }
        $this->expect(')');
        return ['(' . implode(', ', $parts) . ')', $names];
    }

    /** Parenthesised call arguments: "(a, b)". */
    private function argList(): string
    {
        $this->expect('(');
        $args = [];
        while ($this->v() !== ')') {
            $args[] = $this->expr([',', ')']);
            if ($this->v() === ',') {
                $this->i++;
            }
        }
        $this->expect(')');
        return '(' . implode(', ', $args) . ')';
    }

    private function returnType(array $extra): string
    {
        if ($this->v() !== ':') {
            return '';
        }
        $this->i++;
        return ' -> ' . $this->typeExpr(array_merge(['{', ';'], $extra));
    }

    /** Type text up to a stop token or a variable. `?T` becomes `maybe T`. */
    private function typeExpr(array $stops): string
    {
        $s = '';
        while ($this->i < $this->n && $this->k() !== T_VARIABLE && !in_array($this->v(), $stops, true)) {
            $tk = $this->k();
            $tv = $this->next();
            if ($tv === '?') {
                $s .= 'maybe ';
                continue;
            }
            if ($tk === T_STATIC) {
                $tv = 'whoever';
            } elseif (strtolower($tv) === 'self') {
                $tv = 'my type';
            }
            $s .= $tv;
        }
        return $s;
    }

    // ---- classes -------------------------------------------------------

    private function nameList(array $stops): array
    {
        $out = [];
        while ($this->i < $this->n && !in_array($this->v(), $stops, true)) {
            $out[] = $this->next();
            if ($this->v() === ',') {
                $this->i++;
            }
        }
        return $out;
    }

    private function classDecl(): void
    {
        $mods = [];
        while ($this->kw('abstract') || $this->kw('final') || $this->kw('readonly')) {
            $mods[] = strtolower($this->next());
        }
        $kind = strtolower($this->next());
        $name = $this->next();
        $enumType = '';
        if ($kind === 'enum' && $this->v() === ':') {
            $this->i++;
            $enumType = ': ' . $this->typeExpr(['implements', '{']);
        }
        $extends = [];
        $implements = [];
        if ($this->kw('extends')) {
            $this->i++;
            $extends = $this->nameList(['implements', '{']);
        }
        if ($this->kw('implements')) {
            $this->i++;
            $implements = $this->nameList(['{']);
        }
        $lives = $implements !== [] ? ' lives up to ' . implode(', ', $implements) : '';

        $head = match ($kind) {
            'class' => (in_array('abstract', $mods, true) ? 'lore ' : 'main character ') . $name
                . ($extends !== [] ? ' is lowkey a ' . implode(', ', $extends) : '')
                . $lives
                . (in_array('final', $mods, true) ? ", and that's final" : ''),
            'interface' => 'the expectation ' . $name
                . ($extends !== [] ? ' lives up to ' . implode(', ', $extends) : ''),
            'trait' => 'energy ' . $name,
            'enum' => 'the options ' . $name . $enumType . $lives,
            default => $this->fail("unknown class-like: $kind"),
        };

        $this->flush();
        $this->line($head . ' {');
        $this->expect('{');
        $this->depth++;
        $this->members();
        $this->flush();
        $this->expect('}');
        $this->depth--;
        $this->pending = true;
    }

    private function members(): void
    {
        while ($this->i < $this->n && $this->v() !== '}') {
            $this->flush();
            if ($this->k() === T_ATTRIBUTE) {
                foreach ($this->attributes() as $a) {
                    $this->line('ngl ' . $a);
                }
                continue;
            }
            $k = $this->k();
            if ($k === T_DOC_COMMENT) {
                $this->docblock();
                continue;
            }
            if ($k === T_COMMENT) {
                $this->comment();
                continue;
            }
            if ($this->kw('use')) {
                $this->i++;
                $traits = $this->nameList([';', '{']);
                if ($this->v() === '{') {
                    $this->i++;
                    $this->line('brings ' . implode(', ', $traits) . ' energy {');
                    $this->depth++;
                    while ($this->v() !== '}') {
                        $rule = $this->tokensUntil(';');
                        $this->expect(';');
                        $this->line(str_replace([' :: ', '::'], '.', $rule));
                    }
                    $this->expect('}');
                    $this->depth--;
                    $this->line('}');
                    continue;
                }
                $this->expect(';');
                $this->line('brings ' . implode(', ', $traits) . ' energy');
                continue;
            }
            if ($this->kw('case')) {
                $this->i++;
                $caseName = $this->next();
                $val = '';
                if ($this->v() === '=') {
                    $this->i++;
                    $val = ' = ' . $this->expr([';']);
                }
                $this->expect(';');
                $this->line('option ' . $caseName . $val);
                continue;
            }

            $vis = '';
            $static = false;
            $abstract = false;
            $final = false;
            $ro = false;
            while (true) {
                $w = strtolower($this->v());
                if ($w === 'public' || $w === 'var') {
                    $vis = 'out loud ';
                } elseif ($w === 'protected') {
                    $vis = 'lowkey ';
                } elseif ($w === 'private') {
                    $vis = 'secretly ';
                } elseif ($w === 'static') {
                    $static = true;
                } elseif ($w === 'abstract') {
                    $abstract = true;
                } elseif ($w === 'final') {
                    $final = true;
                } elseif ($w === 'readonly') {
                    $ro = true;
                } else {
                    break;
                }
                $this->i++;
            }
            if ($vis === '') {
                $vis = 'out loud ';
            }
            $sMod = $static ? 'always ' : '';

            if ($this->kw('const')) {
                $this->i++;
                $constName = $this->next();
                $this->expect('=');
                $this->line($vis . 'forever ' . $constName . ' = ' . $this->expr([';']));
                $this->expect(';');
                continue;
            }

            if ($this->kw('function')) {
                $this->i++;
                if ($this->v() === '&') {
                    $this->i++;
                }
                $name = $this->next();
                [$sig, $names] = $this->params();
                $ret = $this->returnType([]);
                $magic = self::MAGIC[$name] ?? null;
                $head = $vis . $sMod . ($magic !== null ? $magic : "can $name") . $sig . $ret;
                if ($abstract || $this->v() === ';') {
                    $this->expect(';');
                    $this->line($head . ' eventually');
                    continue;
                }
                if ($final) {
                    $head .= ", and that's final";
                }
                $this->scoped($head, $names);
                continue;
            }

            // property: [type] $name [= default];
            $type = $this->typeExpr(['=', ';', ',']);
            if ($this->k() !== T_VARIABLE) {
                $this->fail('expected a property or method');
            }
            $propName = $this->varName($this->next());
            $def = '';
            if ($this->v() === '=') {
                $this->i++;
                $def = ' = ' . $this->expr([';']);
            }
            $this->expect(';');
            $this->line($vis . $sMod . ($ro ? 'no take-backs ' : '') . 'has ' . $propName
                . ($type !== '' ? ': ' . $type : '') . $def);
        }
        $this->flush();
    }

    // ---- comments ------------------------------------------------------

    private function docblock(): void
    {
        $txt = $this->next();
        $inner = preg_replace('~^/\*\*|\*/$~', '', $txt);
        $lines = explode("\n", $inner);
        if (count($lines) === 1) {
            $this->line('tea: ' . trim($inner) . ' :tea');
            return;
        }
        $this->line('tea:');
        $last = count($lines) - 1;
        foreach ($lines as $idx => $l) {
            $content = trim($l);
            if (($idx === 0 || $idx === $last) && $content === '') {
                continue;
            }
            $this->lines[] = rtrim($this->ind() . ' ' . ltrim($l));
        }
        $this->line(':tea');
    }

    private function comment(): void
    {
        $txt = $this->next();
        if (str_starts_with($txt, '/*')) {
            $body = preg_replace('~^/\*+|\*+/$~', '', $txt);
            foreach (explode("\n", $body) as $l) {
                $this->line(rtrim('ngl ' . trim($l, " \t*")));
            }
            return;
        }
        $this->line(rtrim('ngl ' . ltrim(preg_replace('~^(//|#)~', '', rtrim($txt)))));
    }
}

if (realpath($argv[0] ?? "") === realpath(__FILE__)) {
[, $in, $out] = $argv + [null, null, null];
if ($in === null || $out === null) {
    fwrite(STDERR, "usage: php tools/port.php <in.php> <out.vibe>\n");
    exit(2);
}
file_put_contents($out, (new Port((string) file_get_contents($in)))->run());
}
