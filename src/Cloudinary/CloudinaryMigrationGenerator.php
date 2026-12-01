<?php

namespace Franciscovillaquiran\LaravelRelationGenerator\Cloudinary;

use RuntimeException;

class CloudinaryMigrationGenerator
{
    public function source(string $table, string $field): string
    {
        foreach (['table' => $table, 'field' => $field] as $label => $identifier) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
                throw new RuntimeException("Cloudinary {$label} must be a simple SQL identifier.");
            }
        }

        $tableLiteral = var_export($table, true);
        $fieldLiteral = var_export($field, true);

        return "<?php\n\n"
            . "use Illuminate\\Database\\Migrations\\Migration;\n"
            . "use Illuminate\\Database\\Schema\\Blueprint;\n"
            . "use Illuminate\\Support\\Facades\\Schema;\n\n"
            . "return new class extends Migration\n"
            . "{\n"
            . "    public function up(): void\n"
            . "    {\n"
            . "        Schema::table({$tableLiteral}, function (Blueprint \$table): void {\n"
            . "            \$table->text({$fieldLiteral})->nullable();\n"
            . "        });\n"
            . "    }\n\n"
            . "    public function down(): void\n"
            . "    {\n"
            . "        Schema::table({$tableLiteral}, function (Blueprint \$table): void {\n"
            . "            \$table->dropColumn({$fieldLiteral});\n"
            . "        });\n"
            . "    }\n"
            . "};\n";
    }
}
