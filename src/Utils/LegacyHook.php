<?php

namespace Virdiggg\SeederCi3\Utils;

/**
 * Copies the migration callback of a 2.x project into the PostMigration hook of 3.x.
 *
 * In 2.x the callback lives in the destructor of application/controllers/App.php:
 *
 *   public function __destruct()
 *   {
 *       if ($this->migrateCalled) {
 *           // callback
 *       }
 *   }
 *
 * App.php itself is never changed: "php index.php app migrate" still uses its destructor,
 * while "php ci3 migrate" uses the hook.
 *
 * This class has no dependency, bootstrap/install.php loads it without the autoloader.
 */
class LegacyHook
{
  const MARKER = '// Migrated from legacy App::__destruct()';
  const MARKER_MANUAL = '// TODO: legacy App::__destruct(), adjust it by hand';

  const NOTHING = 'nothing';
  const MIGRATED = 'migrated';
  const MANUAL = 'manual';
  const FAILED = 'failed';

  /**
   * @param string $appFile  Path of the 2.x App.php
   * @param string $hookFile Path of PostMigration.php
   *
   * @return array ['status' => one of the constants above, 'message' => string]
   */
  public function migrate($appFile, $hookFile)
  {
    if (!is_file($appFile) || !is_file($hookFile)) {
      return $this->result(self::NOTHING);
    }

    $hook = (string) file_get_contents($hookFile);
    if (!$this->isValid($hook)) {
      return $this->result(
        self::FAILED,
        $hookFile . ' has a syntax error, fix it or delete it and run "php ci3 init" again.'
      );
    }

    if (strpos($hook, self::MARKER) !== false || strpos($hook, self::MARKER_MANUAL) !== false) {
      return $this->result(self::NOTHING);
    }

    $app = (string) file_get_contents($appFile);
    if (!$this->isValid($app)) {
      return $this->result(self::FAILED, $appFile . ' has a syntax error, its hook was not migrated.');
    }

    $tokens = $this->tokens($app);
    $destructor = $this->functionBody($tokens, '__destruct');
    if ($destructor === null || !$this->hasCode($destructor)) {
      return $this->result(self::NOTHING);
    }

    list($body, $rest) = $this->callback($destructor);
    if ($body === null) {
      return $this->result(
        self::MANUAL,
        'App::__destruct() does not have "if ($this->migrateCalled) { ... }", move it to ' . $hookFile . ' by hand.'
      );
    }

    if (!$this->hasCode($body)) {
      // Only the commented examples of the 2.x template.
      return $this->result(self::NOTHING);
    }

    $reasons = $this->blockers($tokens, $body);
    $code = $this->indent($body);

    if (count($reasons) > 0) {
      $code = self::MARKER_MANUAL . PHP_EOL
        . '        // It uses ' . implode(', ', $reasons) . ', which the hook does not have.' . PHP_EOL
        . preg_replace('/^(?: {8})?/m', '        // ', $code);
    } else {
      $code = self::MARKER . PHP_EOL . $code;
    }

    $new = $this->inject($hook, $code);
    if ($new === null || !$this->isValid($new)) {
      return $this->result(self::FAILED, 'Could not add the legacy hook to ' . $hookFile . ', move it by hand.');
    }

    if (file_put_contents($hookFile, $new) === false) {
      return $this->result(self::FAILED, 'Unable to write ' . $hookFile);
    }

    if (count($reasons) > 0) {
      return $this->result(
        self::MANUAL,
        'Legacy migration hook was copied to ' . $hookFile . ' as a comment because it uses '
          . implode(', ', $reasons) . '. Adjust it by hand.'
      );
    }

    $message = 'Legacy migration hooks migrated to PostMigration.php';
    if ($this->hasCode($rest)) {
      $message .= '. App::__destruct() also has code outside "if ($this->migrateCalled)", that part was not copied';
    }

    return $this->result(self::MIGRATED, $message);
  }

  private function result($status, $message = '')
  {
    return ['status' => $status, 'message' => $message];
  }

  /**
   * Tokens as [id, text]. Single characters have id null.
   */
  private function tokens($code)
  {
    return array_map(function ($token) {
      return is_array($token) ? [$token[0], $token[1]] : [null, $token];
    }, token_get_all($code));
  }

  private function isValid($code)
  {
    try {
      token_get_all($code, TOKEN_PARSE);
      return true;
    } catch (\ParseError $e) {
      return false;
    }
  }

  private function isBlank($token)
  {
    return in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
  }

  private function hasCode(array $tokens)
  {
    foreach ($tokens as $token) {
      if (!$this->isBlank($token) && $token[1] !== ';') {
        return true;
      }
    }

    return false;
  }

  /**
   * Index of the next token with code, or null.
   */
  private function next(array $tokens, $i)
  {
    for ($i++; $i < count($tokens); $i++) {
      if (!$this->isBlank($tokens[$i])) {
        return $i;
      }
    }

    return null;
  }

  /**
   * Index of the "}" that closes the "{" at $open.
   * Works on tokens, so braces in strings and comments do not count.
   */
  private function closingBrace(array $tokens, $open)
  {
    $depth = 0;
    for ($i = $open; $i < count($tokens); $i++) {
      if ($tokens[$i][1] === '{' || $tokens[$i][0] === T_CURLY_OPEN || $tokens[$i][0] === T_DOLLAR_OPEN_CURLY_BRACES) {
        $depth++;
      } elseif ($tokens[$i][0] === null && $tokens[$i][1] === '}') {
        $depth--;
        if ($depth === 0) {
          return $i;
        }
      }
    }

    return null;
  }

  private function functionBody(array $tokens, $name)
  {
    foreach ($tokens as $i => $token) {
      if ($token[0] !== T_FUNCTION) {
        continue;
      }

      $n = $this->next($tokens, $i);
      if ($n === null || strtolower($tokens[$n][1]) !== $name) {
        continue;
      }

      while ($n < count($tokens) && $tokens[$n][1] !== '{') {
        $n++;
      }
      $end = $this->closingBrace($tokens, $n);

      return $end === null ? null : array_slice($tokens, $n + 1, $end - $n - 1);
    }

    return null;
  }

  /**
   * Split the destructor into the body of "if ($this->migrateCalled) { ... }" and the rest.
   *
   * @return array [array|null $body, array $rest]
   */
  private function callback(array $tokens)
  {
    foreach ($tokens as $i => $token) {
      if ($token[0] !== T_IF) {
        continue;
      }

      $condition = '';
      $n = $i;
      while (($n = $this->next($tokens, $n)) !== null && $tokens[$n][1] !== '{' && $tokens[$n][1] !== ';') {
        $condition .= strtolower($tokens[$n][1]);
      }

      if ($n === null || $tokens[$n][1] !== '{'
        || !preg_match('/^\(\$this->migratecalled(={2,3}true)?\)$/', $condition)) {
        continue;
      }

      $end = $this->closingBrace($tokens, $n);
      if ($end === null) {
        return [null, $tokens];
      }

      return [
        array_slice($tokens, $n + 1, $end - $n - 1),
        array_merge(array_slice($tokens, 0, $i), array_slice($tokens, $end + 1)),
      ];
    }

    return [null, $tokens];
  }

  /**
   * Things in the callback that only exist in App.php.
   */
  private function blockers(array $tokens, array $body)
  {
    // Own properties, methods, constants and imported classes of App.php.
    $members = $imports = [];
    $depth = $parens = 0;
    foreach ($tokens as $i => $token) {
      if ($token[1] === '(') {
        $parens++;
      } elseif ($token[1] === ')') {
        $parens--;
      } elseif ($token[1] === '{' || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
        $depth++;
      } elseif ($token[0] === null && $token[1] === '}') {
        $depth--;
      } elseif ($token[0] === T_VARIABLE && $depth === 1 && $parens === 0) {
        $members[strtolower(substr($token[1], 1))] = true;
      } elseif ($token[0] === T_FUNCTION && $depth === 1) {
        $n = $this->next($tokens, $i);
        if ($n !== null) {
          $members[strtolower($tokens[$n][1])] = true;
        }
      } elseif ($token[0] === T_USE && $depth === 0) {
        $statement = '';
        for ($n = $i + 1; $n < count($tokens) && $tokens[$n][1] !== ';'; $n++) {
          $statement .= $tokens[$n][1];
        }
        foreach (preg_split('/[,{}]/', $statement) as $import) {
          if (preg_match('/(\w+)\s*$/', $import, $m)) {
            $imports[strtolower($m[1])] = true;
          }
        }
      }
    }
    // Inherited from MY_AppController, App_ci3 has them as private properties.
    foreach (['str', 'env', 'constructors'] as $private) {
      $members[$private] = true;
    }

    $reasons = [];
    foreach ($body as $i => $token) {
      if (in_array($token[0], [T_STATIC, T_STRING], true) || $token[0] === T_VARIABLE) {
        $n = $this->next($body, $i);
        $isStaticCall = $n !== null && $body[$n][0] === T_DOUBLE_COLON;
        if ($isStaticCall && in_array(strtolower($token[1]), ['self', 'static', 'parent'])) {
          $reasons[] = strtolower($token[1]) . '::';
          continue;
        }

        if ($token[1] === '$this') {
          if ($n === null || $body[$n][0] !== T_OBJECT_OPERATOR) {
            $reasons[] = '$this';
            continue;
          }
          $name = $this->next($body, $n);
          if ($name !== null && isset($members[strtolower($body[$name][1])])) {
            $reasons[] = '$this->' . $body[$name][1];
          }
          continue;
        }
      }

      if ($token[0] !== T_WHITESPACE && isset($imports[strtolower($token[1])]) && $token[0] === T_STRING) {
        $reasons[] = 'the imported class ' . $token[1];
      }
    }

    return array_values(array_unique($reasons));
  }

  /**
   * Code of the callback, with $this replaced by $CI and indented for handle().
   */
  private function indent(array $body)
  {
    $code = '';
    $multiline = false;
    foreach ($body as $token) {
      if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
        && strpos($token[1], "\n") !== false) {
        $multiline = true;
      }
      $code .= $token[0] === T_VARIABLE && $token[1] === '$this' ? '$CI' : $token[1];
    }

    $code = rtrim(preg_replace('/^(?:[ \t]*\R)+/', '', $code));
    if ($multiline) {
      // Changing the indentation would change the text inside the string.
      return $code;
    }

    $lines = preg_split('/\R/', $code);
    $margin = null;
    foreach ($lines as $line) {
      if (trim($line) !== '') {
        $length = strlen($line) - strlen(ltrim($line));
        $margin = $margin === null ? $length : min($margin, $length);
      }
    }

    return implode(PHP_EOL, array_map(function ($line) use ($margin) {
      return trim($line) === '' ? '' : '        ' . substr($line, (int) $margin);
    }, $lines));
  }

  /**
   * Put the code right after "$CI = &get_instance();".
   */
  private function inject($hook, $code)
  {
    if (!preg_match('/\$CI\s*=\s*&\s*get_instance\(\)\s*;/', $hook, $match, PREG_OFFSET_CAPTURE)) {
      return null;
    }

    $at = $match[0][1] + strlen($match[0][0]);

    return substr($hook, 0, $at) . PHP_EOL . PHP_EOL . '        ' . $code . substr($hook, $at);
  }
}
