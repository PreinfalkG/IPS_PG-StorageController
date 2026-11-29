<?php

declare(strict_types=1);

/** Einfacher GEN24-Simulator: wirft eine Exception, wenn bei Mod 3 das Leistungsfenster ungültig wird (-In > Out). */
class Gen24Sim
{
    public $r = ['mod' => 0, 'in' => 100.0, 'out' => 100.0, 'chaGri' => 1, 'minRsv' => 10.0, 'rvrt' => 0];
    public $writes = 0;
    public $log = [];

    public function write(string $name, $value): void
    {
        $new = $this->r;
        $new[$name] = $value;
        if (($new['mod'] & 3) === 3 && (-$new['in']) > $new['out'] + 0.0051) {
            throw new Exception(sprintf('Exception 3: Fenster ungueltig nach Write %s=%s (Mod %d, In %s, Out %s)', $name, $value, $new['mod'], $new['in'], $new['out']));
        }
        $this->r = $new;
        $this->writes++;
        $this->log[] = $name . '=' . $value;
    }

    public function apply(array $writes): void
    {
        foreach ($writes as $w) {
            $this->write($w[0], $w[1]);
        }
    }
}
