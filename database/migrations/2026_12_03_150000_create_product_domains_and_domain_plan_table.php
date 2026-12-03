<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_domains', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'slug']);
        });

        Schema::create('domain_plan', function (Blueprint $table): void {
            $table->foreignId('domain_id')->constrained('product_domains')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['domain_id', 'plan_id']);
            $table->unique('plan_id');
        });

        DB::table('products')->orderBy('id')->eachById(function (object $product): void {
            $domainId = DB::table('product_domains')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'name' => 'General',
                'slug' => 'general',
                'description' => 'Default domain for existing plans.',
                'is_active' => true,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('domain_plan')->insertUsing(
                ['domain_id', 'plan_id', 'created_at', 'updated_at'],
                DB::table('plans')->where('product_id', $product->id)
                    ->selectRaw('? as domain_id, id as plan_id, CURRENT_TIMESTAMP as created_at, CURRENT_TIMESTAMP as updated_at', [$domainId]),
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_plan');
        Schema::dropIfExists('product_domains');
    }
};
