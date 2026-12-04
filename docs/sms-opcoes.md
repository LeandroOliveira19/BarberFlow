# Envio de SMS aos clientes: opções estudadas

Estado: **estudado, não implementado.** O BarberFlow envia hoje tudo por email (Brevo):
o código de confirmação, a confirmação com o link para cancelar, o lembrete do dia anterior
e o aviso ao barbeiro quando o cliente cancela. O SMS seria um segundo canal.

## O que já está preparado

- A tabela `marcacoes` já tem `canal_verificacao` com os valores `email`, `sms` e `ambos`.
- O telemóvel do cliente já é pedido e validado em todas as marcações (formato português).
- O envio seria feito **só no servidor** (PHP). A app Android e a app iOS não precisam de mudar:
  passam a receber o SMS sem nova versão.

## Opções

| Opção | Custo | Prós | Contras |
|---|---|---|---|
| **SMSGate** (sms-gate.app, código aberto) | **Grátis** (só o tarifário do cartão SIM; muitos têm SMS ilimitados) | API REST simples; sem registo; o SMS sai do número da barbearia | Precisa de um telemóvel Android **sempre ligado**, com a app e rede |
| **Brevo** (o mesmo serviço dos emails) | 1,69 créditos por SMS para Portugal; créditos em pacotes de 100; **mínimo 2 €** (cerca de 118 SMS) | A chave e os IPs da UA já estão autorizados; remetente com nome ("RLBarber") | Pago; o plano gratuito não inclui SMS |
| **Twilio** (conta de teste) | Grátis no período de teste | Serviço profissional, bem documentado | Em teste só envia para números verificados e acrescenta um aviso ao texto; depois é pago |

**Recomendação:** para uma barbearia pequena, o **SMSGate** com um telemóvel antigo que fique na barbearia
é a opção sem custos. Se a barbearia preferir não depender de um telemóvel, a **Brevo** é a mais simples de ligar,
porque já é usada nos emails.

## Como seria feito (resumo técnico)

**SMSGate (modo Cloud):**
```
POST https://api.sms-gate.app/3rdparty/v1/messages
Autenticação: Basic (utilizador e senha mostrados na app do telemóvel)
Corpo: {"textMessage": {"text": "RLBarber: o teu código é 123456"}, "phoneNumbers": ["+351912345678"]}
```

**Brevo:**
```
POST https://api.brevo.com/v3/transactionalSMS/send
Cabeçalho: api-key
Corpo: {"sender": "RLBarber", "recipient": "351912345678", "content": "...", "type": "transactional"}
```
(O remetente tem no máximo 11 letras/números; uma mensagem tem 160 caracteres.)

**No código:**
1. `config/sms.php` com `enviarSms(telemovel, texto)`, com a lista de certificados do projeto, como os emails.
2. As chaves no `credenciais.php` (nunca no código).
3. Chamar `enviarSms` onde hoje se envia o email do código, o lembrete e o aviso de cancelamento.
4. Uma opção nas Definições para a barbearia escolher: só email, só SMS ou os dois.
5. Testes com um envio falso, como já se faz nos lembretes.
