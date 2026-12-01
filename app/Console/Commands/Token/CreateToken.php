<?php

namespace App\Console\Commands\Token;

use App\Models\Account;
use App\Models\Token;
use App\Models\TokenType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CreateToken extends Command
{
    protected $signature = 'token:create
                            {account_id : ID аккаунта}
                            {name : Название токена}
                            {token_value : Значение токена}
                            {--token_type=wb_api_token : Тип токена (slug)}
                            {--refresh_token= : Refresh токен}
                            {--expires_at= : Дата истечения срока действия (Y-m-d H:i:s)}
                            {--active : Сделать токен активным}';

    protected $description = 'Создать новый токен доступа';

    public function handle()
    {
        $account = Account::find($this->argument('account_id'));
        if (!$account) {
            $this->error('Аккаунт не найден');
            return 1;
        }

        $tokenType = TokenType::where('slug', $this->option('token_type'))->first();
        if (!$tokenType) {
            $this->error("Тип токена '{$this->option('token_type')}' не найден");
            $this->line('Доступные типы: ' . (TokenType::pluck('slug')->implode(', ') ?: 'нет, создайте командой token-type:create'));
            return 1;
        }

        $tokenData = [
            'account_id' => $account->id,
            'token_type_id' => $tokenType->id,
            'name' => $this->argument('name'),
            'token_value' => $this->argument('token_value'),
            'refresh_token' => $this->option('refresh_token'),
            'is_active' => (bool) $this->option('active'),
        ];

        if ($this->option('expires_at')) {
            $tokenData['expires_at'] = $this->option('expires_at');
        }

        $token = DB::transaction(function () use ($tokenData) {
            // У аккаунта должен быть один активный токен каждого типа
            if ($tokenData['is_active']) {
                Token::where('account_id', $tokenData['account_id'])
                    ->where('token_type_id', $tokenData['token_type_id'])
                    ->update(['is_active' => false]);
            }

            return Token::create($tokenData);
        });

        $this->info("Токен успешно создан!");
        $this->line("ID: " . $token->id);
        $this->line("Название: " . $token->name);
        $this->line("Тип токена: " . $tokenType->name);
        $this->line("Аккаунт: " . $account->name);
        $this->line("Статус: " . ($token->is_active ? 'Активен' : 'Неактивен'));

        return 0;
    }
}
